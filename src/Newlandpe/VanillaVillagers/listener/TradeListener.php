<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\listener;

use Newlandpe\VanillaVillagers\entity\Resident;
use Newlandpe\VanillaVillagers\trading\TradeOffer;
use Newlandpe\VanillaVillagers\trading\TradeRequestProcessor;
use Newlandpe\VanillaVillagers\trading\TradeSession;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\network\mcpe\protocol\ContainerClosePacket;
use pocketmine\network\mcpe\protocol\ItemStackRequestPacket;
use pocketmine\network\mcpe\protocol\ItemStackResponsePacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\player\Player;

/** Manages merchant UI sessions and routes Bedrock trade packets. */
final class TradeListener implements Listener{
	private static ?self $instance = null;
	/** @var array<string, TradeSession> */
	private array $sessions = [];

	public static function initialize(self $instance) : void{
		self::$instance = $instance;
	}

	public static function openFor(Player $player, Resident $resident) : void{
		self::$instance?->open($player, $resident);
	}

	private function open(Player $player, Resident $resident) : void{
		$key = $player->getUniqueId()->toString();
		if($player->getCurrentWindow() !== null){
			$player->removeCurrentWindow();
		}
		$this->closeSession($key);
		$session = new TradeSession($player, $resident);
		$this->sessions[$key] = $session;
		$session->sendOffers();
	}

	public function onPacket(DataPacketReceiveEvent $event) : void{
		$player = $event->getOrigin()->getPlayer();
		if($player === null){
			return;
		}
		$key = $player->getUniqueId()->toString();
		$session = $this->sessions[$key] ?? null;
		if($session === null){
			return;
		}
		$packet = $event->getPacket();
		if($packet instanceof ContainerClosePacket && $packet->windowId === TradeOffer::WINDOW_ID){
			$event->cancel();
			$this->closeSession($key);
			$player->getNetworkSession()->sendDataPacket(ContainerClosePacket::create(TradeOffer::WINDOW_ID, WindowTypes::TRADING, false));
			return;
		}
		$requests = match(true){
			$packet instanceof ItemStackRequestPacket => $packet->getRequests(),
			$packet instanceof PlayerAuthInputPacket && $packet->getItemStackRequest() !== null => [$packet->getItemStackRequest()],
			default => null
		};
		if($requests === null){
			return;
		}
		$hasTradeRequest = false;
		foreach($requests as $request){
			if(TradeRequestProcessor::isTradeRequest($request)){
				$hasTradeRequest = true;
				break;
			}
		}
		if(!$hasTradeRequest){
			return;
		}
		if(!$session->isValid()){
			$event->cancel();
			$this->closeSession($key);
			return;
		}
		$event->cancel();
		$responses = [];
		$shouldRefreshOffers = false;
		foreach($requests as $request){
			if(!TradeRequestProcessor::isTradeRequest($request)){
				$responses[] = TradeRequestProcessor::executePassthrough($player, $request);
				continue;
			}
			[$response, $traded] = TradeRequestProcessor::process($session, $request);
			$responses[] = $response;
			if($traded){
				$shouldRefreshOffers = true;
			}
		}
		$player->getNetworkSession()->sendDataPacket(ItemStackResponsePacket::create($responses));
		if($shouldRefreshOffers){
			$session->sendOffers();
		}
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		$this->closeSession($event->getPlayer()->getUniqueId()->toString());
	}

	private function closeSession(string $key) : void{
		if(isset($this->sessions[$key])){
			$this->sessions[$key]->refund();
			unset($this->sessions[$key]);
		}
	}
}
