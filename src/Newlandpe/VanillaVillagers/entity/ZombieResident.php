<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\entity;

use pocketmine\entity\Zombie;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\player\Player;

final class ZombieResident extends Zombie{
	use Walker;

	private int $outfit;
	private int $job;
	private int $cooldown = 0;

	private function hasLineOfSight(Player $target) : bool{
		foreach(\pocketmine\math\VoxelRayTrace::betweenPoints($this->getEyePos(), $target->getEyePos()) as $point){
			if(!$this->getWorld()->getBlock($point)->isTransparent()){
				return false;
			}
		}
		return true;
	}

	public static function getNetworkTypeId() : string{ return EntityIds::ZOMBIE_VILLAGER_V2; }
	public function getName() : string{ return "Zombie Villager"; }

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->outfit = $nbt->getInt("Outfit", 0);
		$this->job = $nbt->getInt("Job", 0);
	}

	public function saveNBT() : CompoundTag{
		return parent::saveNBT()->setInt("Outfit", $this->outfit)->setInt("Job", $this->job);
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setInt(EntityMetadataProperties::MARK_VARIANT, $this->outfit);
		$properties->setInt(EntityMetadataProperties::VARIANT, $this->job);
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$updated = parent::entityBaseTick($tickDiff);
		if(!$this->isAlive() || !$this->hasGravity() || $this->getViewers() === []){
			return $updated;
		}
		if(($this->cooldown -= $tickDiff) <= 0){
			$this->cooldown = 20;
			$player = $this->getWorld()->getNearestEntity($this->location, 16, Player::class);
			if($player instanceof Player && $player->hasFiniteResources() && $this->hasLineOfSight($player)){
				$this->walk($player->getPosition(), 20);
				if($player->getPosition()->distanceSquared($this->location) <= 3){
					$player->attack(new EntityDamageByEntityEvent($this, $player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 3));
				}
			}
		}
		$this->step($tickDiff);
		return true;
	}
}
