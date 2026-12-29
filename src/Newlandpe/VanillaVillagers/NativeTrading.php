<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers;

use pocketmine\item\VanillaItems;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\protocol\UpdateTradePacket;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\player\Player;

/** Builds the Bedrock merchant offers packet for a villager. */
final class NativeTrading{
	public static function open(Player $player, Resident $resident) : void{
		$recipes = [];
		foreach([0, 1] as $slot){
			[$cost, $result] = TradeForm::offer($resident->getProfession(), $slot);
			$recipes[] = CompoundTag::create()
				->setInt("netId", $slot + 1)
				->setTag("buyA", $cost->nbtSerialize())
				->setTag("buyB", VanillaItems::AIR()->nbtSerialize())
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
		$packet = UpdateTradePacket::create(
			WindowTypes::TRADING,
			WindowTypes::TRADING,
			0,
			0,
			$resident->getId(),
			$player->getId(),
			ucfirst(Profession::JOBS[$resident->getProfession()][0]),
			true,
			false,
			new CacheableNbt(CompoundTag::create()->setTag("Recipes", new ListTag($recipes)))
		);
		$player->getNetworkSession()->sendDataPacket($packet);
	}
}
