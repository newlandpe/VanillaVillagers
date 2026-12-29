<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers;

use pocketmine\form\Form;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;

final class TradeForm implements Form{
	private readonly int $job;

	public function __construct(private readonly Resident $resident){
		$this->job = $resident->getProfession();
	}

	/** @return array{Item, Item} */
	public static function offer(int $job, int $slot) : array{
		[, , $buy, $quantity, $sell, $amount] = Profession::JOBS[$job];
		$parser = StringToItemParser::getInstance();
		return $slot === 0
			? [$parser->parse($buy)->setCount($quantity), VanillaItems::EMERALD()]
			: [VanillaItems::EMERALD(), $parser->parse($sell)->setCount($amount)];
	}

	public function jsonSerialize() : array{
		$buttons = [];
		foreach([0, 1] as $slot){
			[$in, $out] = self::offer($this->job, $slot);
			$buttons[] = ["text" => "{$in->getCount()} × {$in->getName()} → {$out->getCount()} × {$out->getName()}\n" . $this->resident->stock($slot) . " left"];
		}
		return ["type" => "form", "title" => ucfirst(Profession::JOBS[$this->job][0]), "content" => "", "buttons" => $buttons];
	}

	public static function exchange(Inventory $inventory, Item $cost, Item $reward) : bool{
		// Simulate both sides before committing. Never consume renamed or enchanted items.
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

	public function handleResponse(Player $player, $data) : void{
		$r = $this->resident;
		if(!in_array($data, [0, 1], true) || !$player->isAlive() || $player->isSpectator() ||
			$r->isClosed() || !$r->isAlive() || $r->isFlaggedForDespawn() || $r->getWorld() !== $player->getWorld() ||
			$r->getPosition()->distanceSquared($player->getPosition()) > 36 || !$r->canTrade() || $r->getProfession() !== $this->job){
			return;
		}
		if($r->stock($data) <= 0){
			$player->sendActionBarMessage("Out of stock");
			return;
		}
		if(self::exchange($player->getInventory(), ...self::offer($this->job, $data))){
			$r->recordTrade($data);
		}else{
			$player->sendActionBarMessage("Check your items and inventory space");
		}
	}
}
