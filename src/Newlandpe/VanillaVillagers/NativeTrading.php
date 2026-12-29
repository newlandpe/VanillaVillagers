<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers;

use pocketmine\event\Listener;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\protocol\ContainerClosePacket;
use pocketmine\network\mcpe\protocol\ItemStackRequestPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\ItemStackResponsePacket;
use pocketmine\network\mcpe\protocol\UpdateTradePacket;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftRecipeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponse;
use pocketmine\player\Player;

/** Opens Bedrock's merchant UI and handles server-authoritative recipe requests. */
final class NativeTrading implements Listener{
	private static ?self $instance = null;
	/** @var array<string, array{Player, Resident}> */
	private array $traders = [];

	public static function initialize(self $instance) : void{
		self::$instance = $instance;
	}

	public static function openFor(Player $player, Resident $resident) : void{
		self::$instance?->open($player, $resident);
	}

	private function open(Player $player, Resident $resident) : void{
		$this->traders[$player->getUniqueId()->toString()] = [$player, $resident];
		$this->sendOffers($player, $resident);
	}

	public function onPacket(DataPacketReceiveEvent $event) : void{
		$player = $event->getOrigin()->getPlayer();
		if($player === null){
			return;
		}
		$key = $player->getUniqueId()->toString();
		if(($packet = $event->getPacket()) instanceof ContainerClosePacket && $packet->windowId === 2){
			unset($this->traders[$key]);
			return;
		}
		$requests = match(true){
			$packet instanceof ItemStackRequestPacket => $packet->getRequests(),
			$packet instanceof PlayerAuthInputPacket && $packet->getItemStackRequest() !== null => [$packet->getItemStackRequest()],
			default => null
		};
		if($requests === null || !isset($this->traders[$key])){
			return;
		}
		[$traderPlayer, $resident] = $this->traders[$key];
		if(!$this->validSession($traderPlayer, $resident)){
			unset($this->traders[$key]);
			return;
		}
		$responses = [];
		foreach($requests as $request){
			$recipe = null;
			foreach($request->getActions() as $action){
				if($action instanceof CraftRecipeStackRequestAction){
					$recipe = $action;
					break;
				}
			}
			if($recipe === null){
				continue;
			}
			$event->cancel();
			$slot = $recipe->getRecipeId() - 1;
			$success = in_array($slot, [0, 1], true) && $recipe->getRepetitions() === 1
				&& $resident->stock($slot) > 0
				&& TradeOffer::exchange($player->getInventory(), ...TradeOffer::items($resident->getProfession(), $slot));
			if($success){
				$resident->recordTrade($slot);
				$this->sendOffers($player, $resident);
			}else{
				$player->sendActionBarMessage("Trade unavailable or missing payment");
			}
			$responses[] = new ItemStackResponse($success ? ItemStackResponse::RESULT_OK : ItemStackResponse::RESULT_ERROR, $request->getRequestId(), $success ? [] : null);
		}
		if($responses !== []){
			$player->getNetworkSession()->sendDataPacket(ItemStackResponsePacket::create($responses));
		}
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		unset($this->traders[$event->getPlayer()->getUniqueId()->toString()]);
	}

	private function validSession(Player $player, Resident $resident) : bool{
		return $player->isConnected() && $player->isAlive() && !$player->isSpectator() && $resident->isAlive()
			&& !$resident->isClosed() && !$resident->isFlaggedForDespawn() && $resident->canTrade()
			&& $player->getWorld() === $resident->getWorld() && $player->getPosition()->distanceSquared($resident->getPosition()) <= 36;
	}

	private function sendOffers(Player $player, Resident $resident) : void{
		$player->getNetworkSession()->sendDataPacket(self::createOfferPacket($resident, $player->getId()));
	}

	public static function createOfferPacket(Resident $resident, int $playerActorId) : UpdateTradePacket{
		$recipes = [];
		foreach([0, 1] as $slot){
			[$cost, $result] = TradeOffer::items($resident->getProfession(), $slot);
			$recipes[] = CompoundTag::create()
				->setInt("netId", $slot + 1)
				->setTag("buyA", $cost->nbtSerialize())
				->setTag("sell", $result->nbtSerialize())
				->setInt("uses", 12 - $resident->stock($slot))
				->setInt("maxUses", 12)
				->setByte("rewardExp", 1)
				->setInt("tier", 0)
				->setInt("traderExp", 1)
				->setFloat("priceMultiplierA", 0.0)
				->setFloat("priceMultiplierB", 0.0)
				->setInt("demand", 0);
		}
		return UpdateTradePacket::create(
			2, WindowTypes::TRADING, 0, 0, $resident->getId(), $playerActorId,
			ucfirst(Profession::JOBS[$resident->getProfession()][0]), true, false,
			new CacheableNbt(CompoundTag::create()->setTag("Recipes", new ListTag($recipes)))
		);
	}
}
