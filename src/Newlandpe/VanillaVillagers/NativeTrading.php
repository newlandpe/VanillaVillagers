<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers;

use pocketmine\event\Listener;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\item\Item;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\protocol\ContainerClosePacket;
use pocketmine\network\mcpe\protocol\ItemStackRequestPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\ItemStackResponsePacket;
use pocketmine\network\mcpe\protocol\UpdateTradePacket;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftRecipeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\PlaceStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\TakeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponse;
use pocketmine\player\Player;

/** Opens Bedrock's merchant UI and handles server-authoritative recipe requests. */
final class NativeTrading implements Listener{
	private static ?self $instance = null;
	/** @var array<string, array{Player, Resident}> */
	private array $traders = [];
	/** @var array<string, array{Item, Item}> staged Bedrock payment slots */
	private array $payments = [];

	public static function initialize(self $instance) : void{
		self::$instance = $instance;
	}

	public static function openFor(Player $player, Resident $resident) : void{
		self::$instance?->open($player, $resident);
	}

	private function open(Player $player, Resident $resident) : void{
		$key = $player->getUniqueId()->toString();
		$this->refund($player, $key);
		$this->traders[$key] = [$player, $resident];
		$this->payments[$key] = [\pocketmine\item\VanillaItems::AIR(), \pocketmine\item\VanillaItems::AIR()];
		$this->sendOffers($player, $resident);
	}

	public function onPacket(DataPacketReceiveEvent $event) : void{
		$player = $event->getOrigin()->getPlayer();
		if($player === null){
			return;
		}
		$key = $player->getUniqueId()->toString();
		if(($packet = $event->getPacket()) instanceof ContainerClosePacket && $packet->windowId === 2){
			$this->refund($player, $key);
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
			$this->refund($player, $key);
			unset($this->traders[$key]);
			return;
		}
		$responses = [];
		foreach($requests as $request){
			$recipe = null;
			$tradeAction = false;
			foreach($request->getActions() as $action){
				if($this->isPaymentAction($action)){
					$tradeAction = true;
				}
			}
			foreach($request->getActions() as $action){
				if($action instanceof CraftRecipeStackRequestAction){
					$recipe = $action;
					break;
				}
			}
			if($recipe === null && !$tradeAction){
				continue;
			}
			$event->cancel();
			$success = true;
			foreach($request->getActions() as $action){
				if(!$this->isPaymentAction($action)){
					continue;
				}
				$destinationIsPayment = $action instanceof TakeStackRequestAction || $action instanceof PlaceStackRequestAction
					? $this->paymentIndex($action->getDestination()) !== null
					: false;
				// Craft requests consume the already-staged payment and take the virtual result preview.
				if($recipe !== null && !$destinationIsPayment){
					continue;
				}
				if(!$this->movePayment($player, $key, $action)){
					$success = false;
					break;
				}
			}
			if($success && $recipe !== null){
				$slot = $recipe->getRecipeId() - 1;
				$success = in_array($slot, [0, 1], true) && $recipe->getRepetitions() === 1
					&& $resident->stock($slot) > 0 && $this->completeTrade($player, $key, $resident, $slot);
				if($success){
					$resident->recordTrade($slot);
					$this->sendOffers($player, $resident);
				}else{
					$player->sendActionBarMessage("Trade unavailable or missing payment");
				}
			}
			$responses[] = new ItemStackResponse($success ? ItemStackResponse::RESULT_OK : ItemStackResponse::RESULT_ERROR, $request->getRequestId(), $success ? [] : null);
		}
		if($responses !== []){
			$player->getNetworkSession()->sendDataPacket(ItemStackResponsePacket::create($responses));
		}
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		$player = $event->getPlayer();
		$key = $player->getUniqueId()->toString();
		$this->refund($player, $key);
		unset($this->traders[$key]);
	}

	private function isPaymentAction(ItemStackRequestAction $action) : bool{
		if(!$action instanceof TakeStackRequestAction && !$action instanceof PlaceStackRequestAction){
			return false;
		}
		return $this->paymentIndex($action->getSource()) !== null || $this->paymentIndex($action->getDestination()) !== null;
	}

	private function paymentIndex(\pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestSlotInfo $slot) : ?int{
		return match($slot->getContainerName()->getContainerId()){
			ContainerUIIds::TRADE_INGREDIENT1, ContainerUIIds::TRADE2_INGREDIENT1 => 0,
			ContainerUIIds::TRADE_INGREDIENT2, ContainerUIIds::TRADE2_INGREDIENT2 => 1,
			default => null
		};
	}

	private function movePayment(Player $player, string $key, ItemStackRequestAction $action) : bool{
		if(!$action instanceof TakeStackRequestAction && !$action instanceof PlaceStackRequestAction){
			return false;
		}
		$sourceSlot = $action->getSource();
		$destinationSlot = $action->getDestination();
		$sourcePayment = $this->paymentIndex($sourceSlot);
		$destinationPayment = $this->paymentIndex($destinationSlot);
		if(($sourcePayment === null) === ($destinationPayment === null)){
			return false;
		}
		$count = $action->getCount();
		if($count < 1){
			return false;
		}
		if($destinationPayment !== null){
			[$sourceInventory, $inventorySlot] = $this->inventoryLocation($sourceSlot, $player) ?? [null, null];
			if(!$sourceInventory instanceof Inventory || !is_int($inventorySlot)){
				return false;
			}
			$item = $sourceInventory->getItem($inventorySlot);
			if($item->isNull() || $item->getCount() < $count){
				return false;
			}
			$staged = TradePayment::stage($this->payments[$key][$destinationPayment], $item, $count);
			if($staged === null){
				return false;
			}
			$this->payments[$key][$destinationPayment] = $staged;
			$item->pop($count);
			$sourceInventory->setItem($inventorySlot, $item);
			return true;
		}
		[$destinationInventory, $inventorySlot] = $this->inventoryLocation($destinationSlot, $player) ?? [null, null];
		$current = $this->payments[$key][$sourcePayment];
		if(!$destinationInventory instanceof Inventory || !is_int($inventorySlot) || $current->isNull() || $current->getCount() < $count){
			return false;
		}
		$copy = new SimpleInventory($destinationInventory->getSize());
		$copy->setContents($destinationInventory->getContents());
		$moving = clone $current;
		$moving->setCount($count);
		if($copy->addItem($moving) !== []){
			return false;
		}
		$current->pop($count);
		$this->payments[$key][$sourcePayment] = $current;
		$destinationInventory->setContents($copy->getContents());
		return true;
	}

	/** @return array{Inventory, int}|null */
	private function inventoryLocation(\pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestSlotInfo $slot, Player $player) : ?array{
		$id = $slot->getContainerName()->getContainerId();
		$inventory = match($id){
			ContainerUIIds::INVENTORY, ContainerUIIds::COMBINED_HOTBAR_AND_INVENTORY, ContainerUIIds::HOTBAR => $player->getInventory(),
			ContainerUIIds::CURSOR => $player->getCursorInventory(),
			default => null
		};
		$index = $id === ContainerUIIds::CURSOR ? 0 : $slot->getSlotId();
		return $inventory !== null && $inventory->slotExists($index) ? [$inventory, $index] : null;
	}

	private function completeTrade(Player $player, string $key, Resident $resident, int $offer) : bool{
		[$cost, $reward] = TradeOffer::items($resident->getProfession(), $offer);
		foreach($this->payments[$key] as $index => $payment){
			if($cost->equals($payment) && $payment->getCount() >= $cost->getCount()){
				$copy = new SimpleInventory($player->getInventory()->getSize());
				$copy->setContents($player->getInventory()->getContents());
				if($copy->addItem($reward) !== []){
					return false;
				}
				$payment->pop($cost->getCount());
				$this->payments[$key][$index] = $payment;
				$player->getInventory()->setContents($copy->getContents());
				return true;
			}
		}
		return TradeOffer::exchange($player->getInventory(), $cost, $reward);
	}

	private function refund(Player $player, string $key) : void{
		foreach($this->payments[$key] ?? [] as $item){
			if(!$item->isNull()){
				foreach($player->getInventory()->addItem($item) as $leftover){
					$player->getWorld()->dropItem($player->getPosition(), $leftover);
				}
			}
		}
		unset($this->payments[$key]);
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
