<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\trading;

use Newlandpe\VanillaVillagers\entity\Resident;
use Newlandpe\VanillaVillagers\village\Profession;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\network\mcpe\protocol\UpdateTradePacket;
use function ucfirst;

final class TradeOffer{
	public const WINDOW_ID = 101;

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

	public static function createPacket(Resident $resident, int $playerActorId) : UpdateTradePacket{
		$recipes = [];
		foreach([0, 1] as $slot){
			[$cost, $result] = self::items($resident->getProfession(), $slot);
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
