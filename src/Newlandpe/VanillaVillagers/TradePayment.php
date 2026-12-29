<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers;

use pocketmine\item\Item;

/** Safely combines an incoming stack with a Bedrock merchant payment slot. */
final class TradePayment{
	public static function stage(Item $current, Item $incoming, int $count) : ?Item{
		if($incoming->isNull() || $count < 1 || $count > $incoming->getCount()){
			return null;
		}
		if($current->isNull()){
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
