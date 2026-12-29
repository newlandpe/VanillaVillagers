<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\village;

use pocketmine\item\StringToItemParser;

final class Profession{
	public const NONE = 0;
	public const NITWIT = 14;

	// Bedrock villager_v2 variant order. Each job has a buy and a sell offer.
	public const JOBS = [
		1 => ["farmer", "composter", "wheat", 20, "bread", 6],
		2 => ["fisherman", "barrel", "string", 20, "cooked_cod", 4],
		3 => ["shepherd", "loom", "white_wool", 18, "white_carpet", 4],
		4 => ["fletcher", "fletching_table", "stick", 32, "arrow", 16],
		5 => ["librarian", "lectern", "paper", 24, "glass", 4],
		6 => ["cartographer", "cartography_table", "paper", 24, "glass_pane", 6],
		7 => ["cleric", "brewing_stand", "rotten_flesh", 32, "redstone", 2],
		8 => ["armorer", "blast_furnace", "coal", 15, "chainmail_boots", 1],
		9 => ["weaponsmith", "grindstone", "iron_ingot", 4, "stone_axe", 1],
		10 => ["toolsmith", "smithing_table", "iron_ingot", 4, "stone_pickaxe", 1],
		11 => ["butcher", "smoker", "raw_chicken", 14, "cooked_porkchop", 5],
		12 => ["leatherworker", "cauldron", "leather", 6, "leather_cap", 1],
		13 => ["mason", "stonecutter", "clay_ball", 10, "brick", 10]
	];

	public static function fromName(string $name) : int{
		foreach(self::JOBS as $id => [$profession]){
			if($profession === $name){
				return $id;
			}
		}
		return $name === "nitwit" ? self::NITWIT : self::NONE;
	}

	public static function at(int $typeId) : int{
		static $ids = null;
		if($ids === null){
			$ids = [];
			foreach(self::JOBS as $job => [, $name]){
				$item = StringToItemParser::getInstance()->parse($name);
				if($item !== null){
					$ids[$item->getBlock()->getTypeId()] = $job;
				}
			}
		}
		return $ids[$typeId] ?? self::NONE;
	}
}
