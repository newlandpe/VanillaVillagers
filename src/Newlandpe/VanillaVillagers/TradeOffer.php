<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers;

use pocketmine\inventory\Inventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;

final class TradeOffer{
	/** @return array{Item, Item} cost and result */
	public static function items(int $job, int $slot) : array{
		[, , $buy, $quantity, $sell, $amount] = Profession::JOBS[$job];
		$parser = StringToItemParser::getInstance();
		return $slot === 0
			? [$parser->parse($buy)->setCount($quantity), VanillaItems::EMERALD()]
			: [VanillaItems::EMERALD(), $parser->parse($sell)->setCount($amount)];
	}

	public static function exchange(Inventory $inventory, Item $cost, Item $reward) : bool{
		$copy = new SimpleInventory($inventory->getSize());
		$copy->setContents($inventory->getContents());
		$remaining = $cost->getCount();
		foreach($copy->getContents() as $slot => $item){
			if(!$cost->equals($item)){
				continue;
			}
			$take = min($remaining, $item->getCount());
			$item->pop($take);
			$copy->setItem($slot, $item);
			$remaining -= $take;
			if($remaining === 0){
				break;
			}
		}
		if($remaining !== 0 || $copy->addItem($reward) !== []){
			return false;
		}
		$inventory->setContents($copy->getContents());
		return true;
	}
}
