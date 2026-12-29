<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\entity;

use Newlandpe\VanillaVillagers\listener\TradeListener;
use Newlandpe\VanillaVillagers\village\Profession;
use Newlandpe\VanillaVillagers\village\VillageSites;
use pocketmine\block\Bed;
use pocketmine\entity\Location;
use pocketmine\entity\Villager;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\player\Player;

final class Resident extends Villager{
	use Walker;

	private int $outfit;
	private int $age;
	private bool $traded;
	private bool $fed;
	private bool $sleeping = false;
	private int $restock;
	private int $think = 0;
	private int $search = 0;
	private ?Vector3 $bed = null;
	private ?Vector3 $work = null;
	/** @var int[] */
	private array $stock;

	public static function getNetworkTypeId() : string{ return EntityIds::VILLAGER_V2; }
	public function isBaby() : bool{ return $this->age < 0; }
	public function bed() : ?Vector3{ return $this->bed; }
	public function workplace() : ?Vector3{ return $this->work; }
	public function hasTraded() : bool{ return $this->traded; }
	public function stock(int $slot) : int{ return $this->stock[$slot]; }

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->outfit = $nbt->getInt("Outfit", 0);
		$this->age = $nbt->getInt("Age", 0);
		$this->setProfession($this->isBaby() ? Profession::NONE : $nbt->getInt("Job", 0));
		if($this->isBaby()){
			$this->setScale(0.5);
		}
		$this->traded = (bool) $nbt->getByte("Traded", 0);
		$this->fed = (bool) $nbt->getByte("Fed", 0);
		$this->stock = [$nbt->getInt("Buy", 12), $nbt->getInt("Sell", 12)];
		$this->restock = $nbt->getInt("Restock", 0);
		foreach(["bed", "work"] as $key){
			if(($pos = $nbt->getCompoundTag($key)) !== null){
				$this->$key = new Vector3($pos->getInt("x"), $pos->getInt("y"), $pos->getInt("z"));
			}
		}
		$this->think = mt_rand(1, 40);
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT()->setInt("Outfit", $this->outfit)->setInt("Job", $this->getProfession())
			->setInt("Age", $this->age)->setByte("Traded", (int) $this->traded)->setByte("Fed", (int) $this->fed)
			->setInt("Buy", $this->stock[0])->setInt("Sell", $this->stock[1])->setInt("Restock", $this->restock);
		foreach(["bed", "work"] as $key){
			if(($pos = $this->$key) !== null){
				$nbt->setTag($key, CompoundTag::create()->setInt("x", $pos->getFloorX())->setInt("y", $pos->getFloorY())->setInt("z", $pos->getFloorZ()));
			}
		}
		return $nbt;
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setInt(EntityMetadataProperties::MARK_VARIANT, $this->outfit);
		$properties->setGenericFlag(EntityMetadataFlags::BABY, $this->isBaby());
		$properties->setGenericFlag(EntityMetadataFlags::SLEEPING, $this->sleeping);
		if($this->sleeping && $this->bed !== null){
			$properties->setBlockPos(EntityMetadataProperties::PLAYER_BED_POSITION, BlockPosition::fromVector3($this->bed));
		}
	}

	public function refreshSites() : void{
		$world = $this->getWorld();
		if($this->work !== null && $world->isChunkLoaded($this->work->getFloorX() >> 4, $this->work->getFloorZ() >> 4)
			&& Profession::at($world->getBlock($this->work)->getTypeId()) !== $this->getProfession()){
			$this->work = null;
			if(!$this->traded){
				$this->setProfession(Profession::NONE);
			}
		}
		if($this->bed !== null && $world->isChunkLoaded($this->bed->getFloorX() >> 4, $this->bed->getFloorZ() >> 4)){
			$b = $world->getBlock($this->bed);
			if(!$b instanceof Bed || !$b->isHeadPart() || $b->getOtherHalf() === null){
				$this->bed = null;
			}
		}
		$seek = !$this->isBaby() && $this->getProfession() !== Profession::NITWIT && $this->work === null;
		if($this->bed === null || $seek){
			[$bed, $job] = VillageSites::find($this, $this->bed === null, $seek);
			$this->bed ??= $bed;
			if($job !== null){
				$this->work = $job;
				$this->setProfession(Profession::at($world->getBlock($job)->getTypeId()));
			}
		}
	}

	public function canTrade() : bool{
		return !$this->sleeping && !$this->isBaby() && isset(Profession::JOBS[$this->getProfession()]);
	}

	public function recordTrade(int $slot) : void{
		$this->traded = true;
		--$this->stock[$slot];
		if($this->restock === 0){
			$this->restock = 12000;
		}
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		if($player->isSpectator() || $this->sleeping || !$this->isAlive()){
			return false;
		}
		$item = $player->getInventory()->getItemInHand();
		if(!$this->fed && $this->age === 0 && $item->equals(VanillaItems::BREAD()) && $item->getCount() >= 3){
			if($player->hasFiniteResources()){
				$item->pop(3);
				$player->getInventory()->setItemInHand($item);
			}
			$this->fed = true;
			return true;
		}
		if($this->canTrade()){
			TradeListener::openFor($player, $this);
			return true;
		}
		return false;
	}

	private function breed() : void{
		foreach($this->getWorld()->getNearbyEntities($this->getBoundingBox()->expandedCopy(4, 2, 4), $this) as $mate){
			if(!$mate instanceof self || !$mate->isAlive() || !$mate->fed || $mate->age !== 0 || $mate->bed === null){
				continue;
			}
			[$bed] = VillageSites::find($this, true, false);
			if($bed !== null){
				$baby = new self(Location::fromObject($this->location, $this->getWorld()),
					CompoundTag::create()->setInt("Outfit", $this->outfit)->setInt("Age", -24000));
				$baby->bed = $bed;
				$baby->spawnToAll();
				$this->fed = $mate->fed = false;
				$this->age = $mate->age = 6000;
			}
			break;
		}
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$updated = parent::entityBaseTick($tickDiff);
		if(!$this->isAlive()){
			return $updated;
		}
		if($this->isBaby()){
			$this->age = min(0, $this->age + $tickDiff);
			if(!$this->isBaby()){
				$this->setScale(1.0);
				$this->networkPropertiesDirty = true;
				$this->search = 0;
			}
		}else{
			$this->age = max(0, $this->age - $tickDiff);
		}
		$this->restock = max(0, $this->restock - $tickDiff);
		$this->search -= $tickDiff;
		if(!$this->hasGravity() || $this->getViewers() === []){
			return true;
		}
		if(($this->think -= $tickDiff) <= 0){
			$this->think = 40;
			$time = $this->getWorld()->getTimeOfDay();
			$night = $time >= 12500 && $time < 23500;
			if($this->search <= 0){
				$this->search = mt_rand(100, 200);
				$this->refreshSites();
				if(!$night && $this->fed && $this->bed !== null && $this->age === 0){
					$this->breed();
				}
			}
			$target = $night ? $this->bed : $this->work;
			$near = $target !== null && $this->location->distanceSquared($target->add(0.5, 0, 0.5)) <= 4;
			$asleep = $night && $near && ($block = $this->getWorld()->getBlock($target)) instanceof Bed && !$block->isOccupied();
			if($asleep !== $this->sleeping){
				$this->sleeping = $asleep;
				$this->networkPropertiesDirty = true;
			}
			if(!$night && $near && $this->restock === 0 && Profession::at($this->getWorld()->getBlock($target)->getTypeId()) === $this->getProfession()){
				$this->stock = [12, 12];
			}
			if(!$night && ($target === null || mt_rand(0, 3) === 0)){
				$target = $this->location->add(mt_rand(-3, 3), 0, mt_rand(-3, 3));
			}
			$this->walk($asleep ? null : $target?->add(0.5, 0, 0.5), 35);
		}
		$this->step($tickDiff);
		return true;
	}
}
