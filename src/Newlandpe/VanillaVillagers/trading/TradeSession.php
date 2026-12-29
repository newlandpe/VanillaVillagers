<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\trading;

use Newlandpe\VanillaVillagers\entity\Resident;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;

/** Holds per-player merchant state and staged payment slots with server stack IDs. */
final class TradeSession{
	/** @var array{Item, Item} */
	private array $payments;
	/** @var array{int, int} */
	private array $paymentStackIds = [0, 0];
	private static int $nextPaymentStackId = 1_000_000;

	public function __construct(
		public readonly Player $player,
		public readonly Resident $resident
	){
		$this->payments = [VanillaItems::AIR(), VanillaItems::AIR()];
	}

	public function isValid() : bool{
		return $this->player->isConnected() && $this->player->isAlive() && !$this->player->isSpectator()
			&& $this->resident->isAlive() && !$this->resident->isClosed() && !$this->resident->isFlaggedForDespawn()
			&& $this->resident->canTrade() && $this->player->getWorld() === $this->resident->getWorld()
			&& $this->player->getPosition()->distanceSquared($this->resident->getPosition()) <= 36;
	}

	public function getPayment(int $idx) : Item{
		return $this->payments[$idx];
	}

	public function getPaymentStackId(int $idx) : int{
		return $this->paymentStackIds[$idx];
	}

	public function setPayment(int $idx, Item $item) : void{
		$this->payments[$idx] = clone $item;
		$this->paymentStackIds[$idx] = $item->isNull() ? 0 : ++self::$nextPaymentStackId;
	}

	public function swapPayments(int $idx1, int $idx2) : void{
		if($idx1 === $idx2){
			return;
		}
		[$this->payments[$idx1], $this->payments[$idx2]] = [$this->payments[$idx2], $this->payments[$idx1]];
		[$this->paymentStackIds[$idx1], $this->paymentStackIds[$idx2]] = [$this->paymentStackIds[$idx2], $this->paymentStackIds[$idx1]];
	}

	public function hasPayment(Item $cost, int $neededCount) : bool{
		foreach($this->payments as $payment){
			if($cost->equals($payment) && $payment->getCount() >= $neededCount){
				return true;
			}
		}
		return false;
	}

	public function consumePayment(int $idx, int $count) : bool{
		if(($idx !== 0 && $idx !== 1) || $count < 1){
			return false;
		}
		$current = $this->payments[$idx];
		if($current->isNull() || $current->getCount() < $count){
			return false;
		}
		$remaining = clone $current;
		$remaining->pop($count);
		$this->setPayment($idx, $remaining);
		return true;
	}

	public function consumeMatchingPayment(Item $cost, int $count) : ?int{
		foreach([0, 1] as $idx){
			$payment = $this->payments[$idx];
			if($cost->equals($payment) && $payment->getCount() >= $count){
				$this->consumePayment($idx, $count);
				return $idx;
			}
		}
		return null;
	}

	/** @return array{array{Item, Item}, array{int, int}} */
	public function snapshot() : array{
		return [[clone $this->payments[0], clone $this->payments[1]], $this->paymentStackIds];
	}

	/** @param array{array{Item, Item}, array{int, int}} $snapshot */
	public function restore(array $snapshot) : void{
		$this->payments = $snapshot[0];
		$this->paymentStackIds = $snapshot[1];
	}

	public function refund() : void{
		foreach($this->payments as $item){
			if(!$item->isNull()){
				foreach($this->player->getInventory()->addItem($item) as $leftover){
					$this->player->getWorld()->dropItem($this->player->getPosition(), $leftover);
				}
			}
		}
		$this->payments = [VanillaItems::AIR(), VanillaItems::AIR()];
		$this->paymentStackIds = [0, 0];
	}

	public function sendOffers() : void{
		$this->player->getNetworkSession()->sendDataPacket(TradeOffer::createPacket($this->resident, $this->player->getId()));
	}
}
