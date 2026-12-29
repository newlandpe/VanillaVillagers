<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\trading;

use pocketmine\inventory\Inventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\inventory\transaction\TransactionCancelledException;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\item\Durable;
use pocketmine\item\Item;
use pocketmine\network\mcpe\handler\ItemStackRequestExecutor;
use pocketmine\network\mcpe\handler\ItemStackRequestProcessException;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\FullContainerName;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftingConsumeInputStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftRecipeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\DeprecatedCraftingResultsStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequest;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestSlotInfo;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\PlaceStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\SwapStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\TakeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponse;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponseContainerInfo;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponseSlotInfo;
use pocketmine\network\mcpe\protocol\types\inventory\UIInventorySlotOffset;
use pocketmine\player\Player;
use function array_key_first;
use function in_array;
use function is_int;

/** Executes merchant ItemStackRequests and builds Bedrock ItemStackResponses. */
final class TradeRequestProcessor{

	public static function isTradeRequest(ItemStackRequest $request) : bool{
		foreach($request->getActions() as $action){
			if($action instanceof CraftRecipeStackRequestAction){
				return true;
			}
			if($action instanceof CraftingConsumeInputStackRequestAction && self::paymentIndex($action->getSource()) !== null){
				return true;
			}
			if($action instanceof SwapStackRequestAction
				&& (self::paymentIndex($action->getSlot1()) !== null || self::paymentIndex($action->getSlot2()) !== null)){
				return true;
			}
			if($action instanceof TakeStackRequestAction || $action instanceof PlaceStackRequestAction){
				$src = $action->getSource();
				$dst = $action->getDestination();
				if(self::paymentIndex($src) !== null || self::paymentIndex($dst) !== null
					|| $src->getContainerName()->getContainerId() === ContainerUIIds::CREATED_OUTPUT){
					return true;
				}
			}
		}
		return false;
	}

	public static function executePassthrough(Player $player, ItemStackRequest $request) : ItemStackResponse{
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
	public static function process(TradeSession $session, ItemStackRequest $request) : array{
		$player = $session->player;
		$resident = $session->resident;
		$invManager = $player->getNetworkSession()->getInvManager();
		$playerInv = $player->getInventory();
		$cursorInv = $player->getCursorInventory();

		$savedSession = $session->snapshot();
		$savedPlayerContents = self::cloneContents($playerInv);
		$savedCursorContents = self::cloneContents($cursorInv);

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
					if(!$session->hasPayment($unitCost, $totalCostCount)){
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
					$srcIdx = self::paymentIndex($srcSlot);
					$count = $action->getCount();
					if($expectedCost === null || $srcIdx === null || $count < 1
						|| !$expectedCost->equals($session->getPayment($srcIdx))
						|| !$session->consumePayment($srcIdx, $count)){
						$success = false;
						break;
					}
					$consumedInputCount += $count;
					self::recordPaymentSlot($changedSlots, $session, $srcSlot->getContainerName()->getContainerId(), $srcSlot->getSlotId(), $srcIdx);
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
						if($pendingReward === null || $pendingReward->getCount() < $count || self::paymentIndex($dst) !== null){
							$success = false;
							break;
						}
						$dstItem = self::readSlot($session, $dst);
						$staged = $dstItem !== null ? TradePayment::stage($dstItem, (clone $pendingReward)->setCount($count), $count) : null;
						if($staged === null || !self::writeSlot($session, $dst, $staged, $invManager, $changedSlots)){
							$success = false;
							break;
						}
						$pendingReward->pop($count);
						continue;
					}
					if(!self::handleMove($session, $src, $dst, $count, $invManager, $changedSlots)){
						$success = false;
						break;
					}
					continue;
				}
				if($action instanceof SwapStackRequestAction){
					if(!self::handleSwap($session, $action->getSlot1(), $action->getSlot2(), $invManager, $changedSlots)){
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
					$idx = $session->consumeMatchingPayment($expectedCost, $costRemaining);
					if($idx === null){
						$success = false;
					}else{
						$uiSlot = $idx === 0 ? (array_key_first(UIInventorySlotOffset::TRADE2_INGREDIENT) ?? 4) : 5;
						$containerId = $idx === 0 ? ContainerUIIds::TRADE2_INGREDIENT1 : ContainerUIIds::TRADE2_INGREDIENT2;
						self::recordPaymentSlot($changedSlots, $session, $containerId, $uiSlot, $idx);
					}
				}
				if($success && $pendingReward !== null && !$pendingReward->isNull()){
					$success = self::giveRemainderToInventory($playerInv, $pendingReward, $invManager, $changedSlots);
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
			$session->restore($savedSession);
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

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	private static function handleMove(
		TradeSession $session,
		ItemStackRequestSlotInfo $src,
		ItemStackRequestSlotInfo $dst,
		int $count,
		?InventoryManager $invManager,
		array &$changedSlots
	) : bool{
		if(self::sameSlot($session, $src, $dst)){
			return true;
		}
		$srcItem = self::readSlot($session, $src);
		$dstItem = self::readSlot($session, $dst);
		if($srcItem === null || $dstItem === null){
			return false;
		}
		$staged = TradePayment::stage($dstItem, $srcItem, $count);
		if($staged === null){
			return false;
		}
		$remaining = clone $srcItem;
		$remaining->pop($count);
		return self::writeSlot($session, $src, $remaining, $invManager, $changedSlots)
			&& self::writeSlot($session, $dst, $staged, $invManager, $changedSlots);
	}

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	private static function handleSwap(
		TradeSession $session,
		ItemStackRequestSlotInfo $slot1,
		ItemStackRequestSlotInfo $slot2,
		?InventoryManager $invManager,
		array &$changedSlots
	) : bool{
		$p1 = self::paymentIndex($slot1);
		$p2 = self::paymentIndex($slot2);
		if($p1 !== null && $p2 !== null){
			$session->swapPayments($p1, $p2);
			self::recordPaymentSlot($changedSlots, $session, $slot1->getContainerName()->getContainerId(), $slot1->getSlotId(), $p1);
			self::recordPaymentSlot($changedSlots, $session, $slot2->getContainerName()->getContainerId(), $slot2->getSlotId(), $p2);
			return true;
		}
		if(self::sameSlot($session, $slot1, $slot2)){
			return true;
		}
		$item1 = self::readSlot($session, $slot1);
		$item2 = self::readSlot($session, $slot2);
		if($item1 === null || $item2 === null){
			return false;
		}
		return self::writeSlot($session, $slot1, clone $item2, $invManager, $changedSlots)
			&& self::writeSlot($session, $slot2, clone $item1, $invManager, $changedSlots);
	}

	private static function readSlot(TradeSession $session, ItemStackRequestSlotInfo $slot) : ?Item{
		$paymentIdx = self::paymentIndex($slot);
		if($paymentIdx !== null){
			return $session->getPayment($paymentIdx);
		}
		[$inv, $index] = self::inventoryLocation($slot, $session->player) ?? [null, null];
		return $inv instanceof Inventory && is_int($index) ? $inv->getItem($index) : null;
	}

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	private static function writeSlot(
		TradeSession $session,
		ItemStackRequestSlotInfo $slot,
		Item $item,
		?InventoryManager $invManager,
		array &$changedSlots
	) : bool{
		$paymentIdx = self::paymentIndex($slot);
		if($paymentIdx !== null){
			$session->setPayment($paymentIdx, $item);
			self::recordPaymentSlot($changedSlots, $session, $slot->getContainerName()->getContainerId(), $slot->getSlotId(), $paymentIdx);
			return true;
		}
		[$inv, $index] = self::inventoryLocation($slot, $session->player) ?? [null, null];
		if(!$inv instanceof Inventory || !is_int($index)){
			return false;
		}
		self::setPredicted($inv, $index, $item, $invManager);
		self::recordPlayerSlot($changedSlots, $invManager, $slot->getContainerName()->getContainerId(), $slot->getSlotId(), $inv, $index);
		return true;
	}

	private static function sameSlot(TradeSession $session, ItemStackRequestSlotInfo $a, ItemStackRequestSlotInfo $b) : bool{
		$pa = self::paymentIndex($a);
		$pb = self::paymentIndex($b);
		if($pa !== null || $pb !== null){
			return $pa === $pb;
		}
		$locA = self::inventoryLocation($a, $session->player);
		$locB = self::inventoryLocation($b, $session->player);
		return $locA !== null && $locB !== null && $locA[0] === $locB[0] && $locA[1] === $locB[1];
	}

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	private static function giveRemainderToInventory(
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
				self::setPredicted($inv, $slot, $newItem, $invManager);
				self::recordPlayerSlot($changedSlots, $invManager, ContainerUIIds::INVENTORY, $slot, $inv, $slot);
			}
		}
		return true;
	}

	private static function setPredicted(Inventory $inv, int $slot, Item $item, ?InventoryManager $invManager) : void{
		$invManager?->addPredictedSlotChange($inv, $slot, $item);
		$inv->setItem($slot, $item);
	}

	/** @param array<int, array<int, array{Item, int}>> $changedSlots */
	private static function recordPlayerSlot(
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
	private static function recordPaymentSlot(
		array &$changedSlots,
		TradeSession $session,
		int $containerId,
		int $slotId,
		int $paymentIdx
	) : void{
		$item = $session->getPayment($paymentIdx);
		$stackId = $item->isNull() ? 0 : $session->getPaymentStackId($paymentIdx);
		$changedSlots[$containerId][$slotId] = [clone $item, $stackId];
	}

	/** @return array<int, Item> */
	private static function cloneContents(Inventory $inv) : array{
		$copy = [];
		foreach($inv->getContents(true) as $slot => $item){
			$copy[$slot] = clone $item;
		}
		return $copy;
	}

	private static function paymentIndex(ItemStackRequestSlotInfo $slot) : ?int{
		return match($slot->getContainerName()->getContainerId()){
			ContainerUIIds::TRADE_INGREDIENT1, ContainerUIIds::TRADE2_INGREDIENT1 => 0,
			ContainerUIIds::TRADE_INGREDIENT2, ContainerUIIds::TRADE2_INGREDIENT2 => 1,
			default => null
		};
	}

	/** @return array{Inventory, int}|null */
	private static function inventoryLocation(ItemStackRequestSlotInfo $slot, Player $player) : ?array{
		$id = $slot->getContainerName()->getContainerId();
		$inventory = match($id){
			ContainerUIIds::INVENTORY, ContainerUIIds::COMBINED_HOTBAR_AND_INVENTORY, ContainerUIIds::HOTBAR => $player->getInventory(),
			ContainerUIIds::CURSOR => $player->getCursorInventory(),
			default => null
		};
		$index = $id === ContainerUIIds::CURSOR ? 0 : $slot->getSlotId();
		return $inventory !== null && $inventory->slotExists($index) ? [$inventory, $index] : null;
	}
}
