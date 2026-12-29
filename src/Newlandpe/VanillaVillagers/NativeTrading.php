<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers;

use pocketmine\event\Listener;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\inventory\transaction\TransactionCancelledException;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\item\Durable;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\handler\ItemStackRequestExecutor;
use pocketmine\network\mcpe\handler\ItemStackRequestProcessException;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\protocol\ContainerClosePacket;
use pocketmine\network\mcpe\protocol\ItemStackRequestPacket;
use pocketmine\network\mcpe\protocol\ItemStackResponsePacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\UpdateTradePacket;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\FullContainerName;
use pocketmine\network\mcpe\protocol\types\inventory\UIInventorySlotOffset;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftRecipeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftingConsumeInputStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\DeprecatedCraftingResultsStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequest;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestSlotInfo;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\PlaceStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\SwapStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\TakeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponse;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponseContainerInfo;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponseSlotInfo;
use pocketmine\player\Player;
use function array_key_first;
use function in_array;
use function is_int;
use function ucfirst;

/** Opens Bedrock's merchant UI and handles server-authoritative recipe requests. */
final class NativeTrading implements Listener{
	public const WINDOW_ID = 101;

	private static ?self $instance = null;
	/** @var array<string, array{Player, Resident}> */
	private array $traders = [];
	/** @var array<string, array{Item, Item}> staged Bedrock payment slots */
	private array $payments = [];
	/** @var array<string, array{int, int}> server stack network IDs for staged payment slots */
	private array $paymentStackIds = [];
	private int $nextPaymentStackId = 1_000_000;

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
		$this->refund($player, $key);
		$this->traders[$key] = [$player, $resident];
		$this->payments[$key] = [VanillaItems::AIR(), VanillaItems::AIR()];
		$this->paymentStackIds[$key] = [0, 0];
		$this->sendOffers($player, $resident);
	}

	public function onPacket(DataPacketReceiveEvent $event) : void{
		$player = $event->getOrigin()->getPlayer();
		if($player === null){
			return;
		}
		$key = $player->getUniqueId()->toString();
		$packet = $event->getPacket();
		if($packet instanceof ContainerClosePacket && $packet->windowId === self::WINDOW_ID && isset($this->traders[$key])){
			$event->cancel();
			$this->refund($player, $key);
			unset($this->traders[$key]);
			$player->getNetworkSession()->sendDataPacket(ContainerClosePacket::create(self::WINDOW_ID, WindowTypes::TRADING, false));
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
		$hasTradeRequest = false;
		foreach($requests as $request){
			if($this->isTradeRequest($request)){
				$hasTradeRequest = true;
				break;
			}
		}
		if(!$hasTradeRequest){
			return;
		}
		[$traderPlayer, $resident] = $this->traders[$key];
		if(!$this->validSession($traderPlayer, $resident)){
			$event->cancel();
			$this->refund($player, $key);
			unset($this->traders[$key]);
			return;
		}
		$event->cancel();
		$responses = [];
		$shouldRefreshOffers = false;
		foreach($requests as $request){
			if(!$this->isTradeRequest($request)){
				$responses[] = $this->executePassthroughRequest($player, $request);
				continue;
			}
			[$response, $traded] = $this->processTradeRequest($player, $key, $resident, $request);
			$responses[] = $response;
			if($traded){
				$shouldRefreshOffers = true;
			}
		}
		$player->getNetworkSession()->sendDataPacket(ItemStackResponsePacket::create($responses));
		if($shouldRefreshOffers){
			$this->sendOffers($player, $resident);
		}
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		$player = $event->getPlayer();
		$key = $player->getUniqueId()->toString();
		$this->refund($player, $key);
		unset($this->traders[$key]);
	}

	private function isTradeRequest(ItemStackRequest $request) : bool{
		foreach($request->getActions() as $action){
			if($action instanceof CraftRecipeStackRequestAction){
				return true;
			}
			if($action instanceof CraftingConsumeInputStackRequestAction && $this->paymentIndex($action->getSource()) !== null){
				return true;
			}
			if($action instanceof SwapStackRequestAction
				&& ($this->paymentIndex($action->getSlot1()) !== null || $this->paymentIndex($action->getSlot2()) !== null)){
				return true;
			}
			if($action instanceof TakeStackRequestAction || $action instanceof PlaceStackRequestAction){
				$src = $action->getSource();
				$dst = $action->getDestination();
				if($this->paymentIndex($src) !== null || $this->paymentIndex($dst) !== null
					|| $src->getContainerName()->getContainerId() === ContainerUIIds::CREATED_OUTPUT){
					return true;
				}
			}
		}
		return false;
	}

	private function executePassthroughRequest(Player $player, ItemStackRequest $request) : ItemStackResponse{
		$invManager = $player->getNetworkSession()->getInvManager();
		if($invManager === null){
			return new ItemStackResponse(ItemStackResponse::RESULT_ERROR, $request->getRequestId(), null);
		}
		$executor = new ItemStackRequestExecutor($player, $invManager, $request);
		try{
			$transaction = $executor->generateInventoryTransaction();
			if($transaction !== null){
				$player->setUsingItem(false);
				$invManager->setCurrentItemStackRequestId($request->getRequestId());
				$invManager->addTransactionPredictedSlotChanges($transaction);
				try{
					$transaction->execute();
				}catch(TransactionValidationException|TransactionCancelledException){
					$invManager->requestSyncAll();
					return new ItemStackResponse(ItemStackResponse::RESULT_ERROR, $request->getRequestId(), null);
				}finally{
					$invManager->syncMismatchedPredictedSlotChanges();
					$invManager->setCurrentItemStackRequestId(null);
				}
			}
			return $executor->getItemStackResponseBuilder()->build();
		}catch(ItemStackRequestProcessException){
			$invManager->requestSyncAll();
			return new ItemStackResponse(ItemStackResponse::RESULT_ERROR, $request->getRequestId(), null);
		}
	}

	/** @return array{ItemStackResponse, bool} [response, traded] */
	private function processTradeRequest(Player $player, string $key, Resident $resident, ItemStackRequest $request) : array{
		$invManager = $player->getNetworkSession()->getInvManager();
		$playerInv = $player->getInventory();
		$cursorInv = $player->getCursorInventory();

		$savedPayments = [clone $this->payments[$key][0], clone $this->payments[$key][1]];
		$savedPaymentStackIds = $this->paymentStackIds[$key];
		$savedPlayerContents = $this->cloneContents($playerInv);
		$savedCursorContents = $this->cloneContents($cursorInv);

		/** @var array<int, array<int, array{Item, int}>> $changedSlots */
		$changedSlots = [];
		$success = true;
		$tradedOffer = null;
		$tradedReps = 0;
		$expectedCost = null;
		$pendingReward = null;
		$consumedInputCount = 0;

		$invManager?->setCurrentItemStackRequestId($request->getRequestId());
		try{
			foreach($request->getActions() as $action){
				if($action instanceof DeprecatedCraftingResultsStackRequestAction){
					continue;
				}
				if($action instanceof CraftRecipeStackRequestAction){
					$offerSlot = $action->getRecipeId() - 1;
					$reps = $action->getRepetitions();
					if(!in_array($offerSlot, [0, 1], true) || $reps < 1 || $resident->stock($offerSlot) < $reps){
						$success = false;
						break;
					}
					[$unitCost, $unitReward] = TradeOffer::items($resident->getProfession(), $offerSlot);
					$totalCostCount = $unitCost->getCount() * $reps;
					if(!$this->hasStagedPayment($key, $unitCost, $totalCostCount)){
						$success = false;
						break;
					}
					$tradedOffer = $offerSlot;
					$tradedReps = $reps;
					$expectedCost = (clone $unitCost)->setCount($totalCostCount);
					$pendingReward = (clone $unitReward)->setCount($unitReward->getCount() * $reps);
					$consumedInputCount = 0;
					continue;
				}
				if($action instanceof CraftingConsumeInputStackRequestAction){
					$srcSlot = $action->getSource();
					$srcIdx = $this->paymentIndex($srcSlot);
					$count = $action->getCount();
					if($expectedCost === null || $srcIdx === null || $count < 1){
						$success = false;
						break;
					}
					$current = $this->payments[$key][$srcIdx];
					if(!$expectedCost->equals($current) || $current->getCount() < $count){
						$success = false;
						break;
					}
					$remaining = clone $current;
					$remaining->pop($count);
					$this->payments[$key][$srcIdx] = $remaining;
					$this->paymentStackIds[$key][$srcIdx] = $remaining->isNull() ? 0 : $this->nextStackId();
					$consumedInputCount += $count;
					$this->recordPaymentSlot($changedSlots, $key, $srcSlot->getContainerName()->getContainerId(), $srcSlot->getSlotId(), $srcIdx);
					continue;
				}
				if($action instanceof TakeStackRequestAction || $action instanceof PlaceStackRequestAction){
					$src = $action->getSource();
					$dst = $action->getDestination();
					$count = $action->getCount();
					if($count < 1){
						$success = false;
						break;
					}
					if($src->getContainerName()->getContainerId() === ContainerUIIds::CREATED_OUTPUT){
						if($pendingReward === null || $pendingReward->getCount() < $count){
							$success = false;
							break;
						}
						$given = (clone $pendingReward)->setCount($count);
						if(!$this->placeIntoPlayerSlot($player, $dst, $given, $invManager, $changedSlots)){
							$success = false;
							break;
						}
						$pendingReward->pop($count);
						continue;
					}
					if(!$this->handleMoveAction($player, $key, $src, $dst, $count, $invManager, $changedSlots)){
						$success = false;
						break;
					}
					continue;
				}
				if($action instanceof SwapStackRequestAction){
					if(!$this->handleSwapAction($player, $key, $action->getSlot1(), $action->getSlot2(), $invManager, $changedSlots)){
						$success = false;
						break;
					}
					continue;
				}
				$success = false;
				break;
			}

			if($success && $tradedOffer !== null && $expectedCost !== null){
				$costRemaining = $expectedCost->getCount() - $consumedInputCount;
				if($costRemaining > 0){
					$consumed = false;
					foreach([0, 1] as $idx){
						$payment = $this->payments[$key][$idx];
						if($expectedCost->equals($payment) && $payment->getCount() >= $costRemaining){
							$remaining = clone $payment;
							$remaining->pop($costRemaining);
							$this->payments[$key][$idx] = $remaining;
							$this->paymentStackIds[$key][$idx] = $remaining->isNull() ? 0 : $this->nextStackId();
							$uiSlot = $idx === 0 ? (array_key_first(UIInventorySlotOffset::TRADE2_INGREDIENT) ?? 4) : 5;
							$containerId = $idx === 0 ? ContainerUIIds::TRADE2_INGREDIENT1 : ContainerUIIds::TRADE2_INGREDIENT2;
							$this->recordPaymentSlot($changedSlots, $key, $containerId, $uiSlot, $idx);
							$consumed = true;
							break;
						}
					}
					if(!$consumed){
						$success = false;
					}
				}
				if($success && $pendingReward !== null && !$pendingReward->isNull()){
					$success = $this->giveRemainderToInventory($playerInv, $pendingReward, $invManager, $changedSlots);
				}
				if($success){
					for($i = 0; $i < $tradedReps; ++$i){
						$resident->recordTrade($tradedOffer);
					}
				}
			}
		}finally{
			$invManager?->setCurrentItemStackRequestId(null);
		}

		if(!$success){
			$this->payments[$key] = $savedPayments;
			$this->paymentStackIds[$key] = $savedPaymentStackIds;
			$playerInv->setContents($savedPlayerContents);
			$cursorInv->setContents($savedCursorContents);
			$invManager?->requestSyncAll();
			if($tradedOffer !== null){
				$player->sendActionBarMessage("Trade unavailable or missing payment");
			}
			return [new ItemStackResponse(ItemStackResponse::RESULT_ERROR, $request->getRequestId(), null), false];
		}

		return [self::buildResponse($request->getRequestId(), $changedSlots), $tradedOffer !== null];
	}

	private function hasStagedPayment(string $key, Item $cost, int $neededCount) : bool{
		foreach($this->payments[$key] as $payment){
			if($cost->equals($payment) && $payment->getCount() >= $neededCount){
				return true;
			}
		}
		return false;
	}

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	private function handleMoveAction(
		Player $player,
		string $key,
		ItemStackRequestSlotInfo $src,
		ItemStackRequestSlotInfo $dst,
		int $count,
		?InventoryManager $invManager,
		array &$changedSlots
	) : bool{
		$srcPayment = $this->paymentIndex($src);
		$dstPayment = $this->paymentIndex($dst);

		if($srcPayment === null && $dstPayment !== null){
			[$srcInv, $srcSlot] = $this->inventoryLocation($src, $player) ?? [null, null];
			if(!$srcInv instanceof Inventory || !is_int($srcSlot)){
				return false;
			}
			$item = $srcInv->getItem($srcSlot);
			$staged = TradePayment::stage($this->payments[$key][$dstPayment], $item, $count);
			if($staged === null){
				return false;
			}
			$this->payments[$key][$dstPayment] = $staged;
			$this->paymentStackIds[$key][$dstPayment] = $this->nextStackId();
			$remaining = clone $item;
			$remaining->pop($count);
			$this->setPredicted($srcInv, $srcSlot, $remaining, $invManager);
			$this->recordPlayerSlot($changedSlots, $invManager, $src->getContainerName()->getContainerId(), $src->getSlotId(), $srcInv, $srcSlot);
			$this->recordPaymentSlot($changedSlots, $key, $dst->getContainerName()->getContainerId(), $dst->getSlotId(), $dstPayment);
			return true;
		}

		if($srcPayment !== null && $dstPayment === null){
			$current = $this->payments[$key][$srcPayment];
			if($current->isNull() || $current->getCount() < $count){
				return false;
			}
			$moving = (clone $current)->setCount($count);
			if(!$this->placeIntoPlayerSlot($player, $dst, $moving, $invManager, $changedSlots)){
				return false;
			}
			$remaining = clone $current;
			$remaining->pop($count);
			$this->payments[$key][$srcPayment] = $remaining;
			$this->paymentStackIds[$key][$srcPayment] = $remaining->isNull() ? 0 : $this->nextStackId();
			$this->recordPaymentSlot($changedSlots, $key, $src->getContainerName()->getContainerId(), $src->getSlotId(), $srcPayment);
			return true;
		}

		if($srcPayment !== null && $dstPayment !== null){
			if($srcPayment === $dstPayment){
				return true;
			}
			$current = $this->payments[$key][$srcPayment];
			$staged = TradePayment::stage($this->payments[$key][$dstPayment], $current, $count);
			if($staged === null){
				return false;
			}
			$this->payments[$key][$dstPayment] = $staged;
			$this->paymentStackIds[$key][$dstPayment] = $this->nextStackId();
			$remaining = clone $current;
			$remaining->pop($count);
			$this->payments[$key][$srcPayment] = $remaining;
			$this->paymentStackIds[$key][$srcPayment] = $remaining->isNull() ? 0 : $this->nextStackId();
			$this->recordPaymentSlot($changedSlots, $key, $src->getContainerName()->getContainerId(), $src->getSlotId(), $srcPayment);
			$this->recordPaymentSlot($changedSlots, $key, $dst->getContainerName()->getContainerId(), $dst->getSlotId(), $dstPayment);
			return true;
		}

		[$srcInv, $srcSlot] = $this->inventoryLocation($src, $player) ?? [null, null];
		if(!$srcInv instanceof Inventory || !is_int($srcSlot)){
			return false;
		}
		$item = $srcInv->getItem($srcSlot);
		if($item->isNull() || $item->getCount() < $count){
			return false;
		}
		$moving = (clone $item)->setCount($count);
		if(!$this->placeIntoPlayerSlot($player, $dst, $moving, $invManager, $changedSlots)){
			return false;
		}
		$remaining = clone $item;
		$remaining->pop($count);
		$this->setPredicted($srcInv, $srcSlot, $remaining, $invManager);
		$this->recordPlayerSlot($changedSlots, $invManager, $src->getContainerName()->getContainerId(), $src->getSlotId(), $srcInv, $srcSlot);
		return true;
	}

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	private function handleSwapAction(
		Player $player,
		string $key,
		ItemStackRequestSlotInfo $slot1,
		ItemStackRequestSlotInfo $slot2,
		?InventoryManager $invManager,
		array &$changedSlots
	) : bool{
		$p1 = $this->paymentIndex($slot1);
		$p2 = $this->paymentIndex($slot2);

		if($p1 !== null && $p2 !== null){
			[$this->payments[$key][$p1], $this->payments[$key][$p2]] = [$this->payments[$key][$p2], $this->payments[$key][$p1]];
			[$this->paymentStackIds[$key][$p1], $this->paymentStackIds[$key][$p2]] = [$this->paymentStackIds[$key][$p2], $this->paymentStackIds[$key][$p1]];
			$this->recordPaymentSlot($changedSlots, $key, $slot1->getContainerName()->getContainerId(), $slot1->getSlotId(), $p1);
			$this->recordPaymentSlot($changedSlots, $key, $slot2->getContainerName()->getContainerId(), $slot2->getSlotId(), $p2);
			return true;
		}

		if($p1 !== null || $p2 !== null){
			$paymentSlot = $p1 !== null ? $slot1 : $slot2;
			$playerSlot = $p1 !== null ? $slot2 : $slot1;
			$paymentIdx = $p1 ?? $p2;
			if(!is_int($paymentIdx)){
				return false;
			}
			[$inv, $invSlot] = $this->inventoryLocation($playerSlot, $player) ?? [null, null];
			if(!$inv instanceof Inventory || !is_int($invSlot)){
				return false;
			}
			$paymentItem = $this->payments[$key][$paymentIdx];
			$playerItem = $inv->getItem($invSlot);
			$this->payments[$key][$paymentIdx] = clone $playerItem;
			$this->paymentStackIds[$key][$paymentIdx] = $playerItem->isNull() ? 0 : $this->nextStackId();
			$this->setPredicted($inv, $invSlot, clone $paymentItem, $invManager);
			$this->recordPaymentSlot($changedSlots, $key, $paymentSlot->getContainerName()->getContainerId(), $paymentSlot->getSlotId(), $paymentIdx);
			$this->recordPlayerSlot($changedSlots, $invManager, $playerSlot->getContainerName()->getContainerId(), $playerSlot->getSlotId(), $inv, $invSlot);
			return true;
		}

		[$inv1, $i1] = $this->inventoryLocation($slot1, $player) ?? [null, null];
		[$inv2, $i2] = $this->inventoryLocation($slot2, $player) ?? [null, null];
		if(!$inv1 instanceof Inventory || !is_int($i1) || !$inv2 instanceof Inventory || !is_int($i2)){
			return false;
		}
		$item1 = clone $inv1->getItem($i1);
		$item2 = clone $inv2->getItem($i2);
		$this->setPredicted($inv1, $i1, $item2, $invManager);
		$this->setPredicted($inv2, $i2, $item1, $invManager);
		$this->recordPlayerSlot($changedSlots, $invManager, $slot1->getContainerName()->getContainerId(), $slot1->getSlotId(), $inv1, $i1);
		$this->recordPlayerSlot($changedSlots, $invManager, $slot2->getContainerName()->getContainerId(), $slot2->getSlotId(), $inv2, $i2);
		return true;
	}

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	private function placeIntoPlayerSlot(
		Player $player,
		ItemStackRequestSlotInfo $dst,
		Item $incoming,
		?InventoryManager $invManager,
		array &$changedSlots
	) : bool{
		[$dstInv, $dstSlot] = $this->inventoryLocation($dst, $player) ?? [null, null];
		if(!$dstInv instanceof Inventory || !is_int($dstSlot)){
			return false;
		}
		$existing = $dstInv->getItem($dstSlot);
		if($existing->isNull()){
			if($incoming->getCount() > $incoming->getMaxStackSize()){
				return false;
			}
			$this->setPredicted($dstInv, $dstSlot, clone $incoming, $invManager);
		}else{
			if(!$existing->canStackWith($incoming) || $existing->getCount() + $incoming->getCount() > $existing->getMaxStackSize()){
				return false;
			}
			$merged = clone $existing;
			$merged->setCount($existing->getCount() + $incoming->getCount());
			$this->setPredicted($dstInv, $dstSlot, $merged, $invManager);
		}
		$this->recordPlayerSlot($changedSlots, $invManager, $dst->getContainerName()->getContainerId(), $dst->getSlotId(), $dstInv, $dstSlot);
		return true;
	}

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	private function giveRemainderToInventory(
		Inventory $inv,
		Item $reward,
		?InventoryManager $invManager,
		array &$changedSlots
	) : bool{
		$copy = new SimpleInventory($inv->getSize());
		$copy->setContents($inv->getContents());
		if($copy->addItem(clone $reward) !== []){
			return false;
		}
		foreach($copy->getContents(true) as $slot => $newItem){
			if(!$inv->getItem($slot)->equalsExact($newItem)){
				$this->setPredicted($inv, $slot, $newItem, $invManager);
				$this->recordPlayerSlot($changedSlots, $invManager, ContainerUIIds::INVENTORY, $slot, $inv, $slot);
			}
		}
		return true;
	}

	private function setPredicted(Inventory $inv, int $slot, Item $item, ?InventoryManager $invManager) : void{
		$invManager?->addPredictedSlotChange($inv, $slot, $item);
		$inv->setItem($slot, $item);
	}

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	private function recordPlayerSlot(
		array &$changedSlots,
		?InventoryManager $invManager,
		int $containerId,
		int $slotId,
		Inventory $inv,
		int $invSlot
	) : void{
		$item = $inv->getItem($invSlot);
		$stackId = $item->isNull() ? 0 : ($invManager?->getItemStackInfo($inv, $invSlot)?->getStackId() ?? 0);
		$changedSlots[$containerId][$slotId] = [clone $item, $stackId];
	}

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	private function recordPaymentSlot(array &$changedSlots, string $key, int $containerId, int $slotId, int $paymentIdx) : void{
		$item = $this->payments[$key][$paymentIdx];
		$stackId = $item->isNull() ? 0 : $this->paymentStackIds[$key][$paymentIdx];
		$changedSlots[$containerId][$slotId] = [clone $item, $stackId];
	}

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	public static function buildResponse(int $requestId, array $changedSlots) : ItemStackResponse{
		$containers = [];
		foreach($changedSlots as $containerId => $slots){
			if($containerId === ContainerUIIds::CREATED_OUTPUT){
				continue;
			}
			$slotInfos = [];
			foreach($slots as $slotId => [$item, $stackId]){
				$customName = $item->getCustomName();
				$slotInfos[] = new ItemStackResponseSlotInfo(
					$slotId,
					$slotId,
					$item->getCount(),
					$item->isNull() ? 0 : $stackId,
					$customName,
					$customName,
					$item instanceof Durable ? $item->getDamage() : 0
				);
			}
			$containers[] = new ItemStackResponseContainerInfo(new FullContainerName($containerId), $slotInfos);
		}
		return new ItemStackResponse(ItemStackResponse::RESULT_OK, $requestId, $containers);
	}

	private function nextStackId() : int{
		return ++$this->nextPaymentStackId;
	}

	/** @return array<int, Item> */
	private function cloneContents(Inventory $inv) : array{
		$copy = [];
		foreach($inv->getContents(true) as $slot => $item){
			$copy[$slot] = clone $item;
		}
		return $copy;
	}

	private function paymentIndex(ItemStackRequestSlotInfo $slot) : ?int{
		return match($slot->getContainerName()->getContainerId()){
			ContainerUIIds::TRADE_INGREDIENT1, ContainerUIIds::TRADE2_INGREDIENT1 => 0,
			ContainerUIIds::TRADE_INGREDIENT2, ContainerUIIds::TRADE2_INGREDIENT2 => 1,
			default => null
		};
	}

	/** @return array{Inventory, int}|null */
	private function inventoryLocation(ItemStackRequestSlotInfo $slot, Player $player) : ?array{
		$id = $slot->getContainerName()->getContainerId();
		$inventory = match($id){
			ContainerUIIds::INVENTORY, ContainerUIIds::COMBINED_HOTBAR_AND_INVENTORY, ContainerUIIds::HOTBAR => $player->getInventory(),
			ContainerUIIds::CURSOR => $player->getCursorInventory(),
			default => null
		};
		$index = $id === ContainerUIIds::CURSOR ? 0 : $slot->getSlotId();
		return $inventory !== null && $inventory->slotExists($index) ? [$inventory, $index] : null;
	}

	private function refund(Player $player, string $key) : void{
		foreach($this->payments[$key] ?? [] as $item){
			if(!$item->isNull()){
				foreach($player->getInventory()->addItem($item) as $leftover){
					$player->getWorld()->dropItem($player->getPosition(), $leftover);
				}
			}
		}
		unset($this->payments[$key], $this->paymentStackIds[$key]);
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
			self::WINDOW_ID, WindowTypes::TRADING, 0, 0, $resident->getId(), $playerActorId,
			ucfirst(Profession::JOBS[$resident->getProfession()][0]), true, false,
			new CacheableNbt(CompoundTag::create()->setTag("Recipes", new ListTag($recipes)))
		);
	}
}
