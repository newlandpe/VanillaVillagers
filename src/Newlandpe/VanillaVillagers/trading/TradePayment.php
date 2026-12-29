<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\trading;

use pocketmine\item\Item;

/** Safely combines an incoming stack with a target inventory or payment slot. */
final class TradePayment{
	public static function stage(Item $current, Item $incoming, int $count) : ?Item{
		if($incoming->isNull() || $count < 1 || $count > $incoming->getCount()){
			return null;
		}
		if($current->isNull()){
			if($count > $incoming->getMaxStackSize()){
				return null;
			}
			$staged = clone $incoming;
			$staged->setCount($count);
			return $staged;
		}
		if(!$current->equals($incoming) || $current->getCount() + $count > $current->getMaxStackSize()){
			return null;
		}
		$staged = clone $current;
		$staged->setCount($staged->getCount() + $count);
		return $staged;
	}
}
