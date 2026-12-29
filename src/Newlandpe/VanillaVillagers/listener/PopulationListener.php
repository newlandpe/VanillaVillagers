<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\listener;

use Newlandpe\CubiomesGenerator\event\VillageResidentEvent;
use Newlandpe\VanillaVillagers\entity\Resident;
use Newlandpe\VanillaVillagers\entity\ZombieResident;
use Newlandpe\VanillaVillagers\village\Profession;
use pocketmine\entity\Location;
use pocketmine\event\Listener;
use pocketmine\math\AxisAlignedBB;
use pocketmine\nbt\tag\CompoundTag;

final class PopulationListener implements Listener{

	public const OUTFITS = ["plains" => 0, "desert" => 1, "jungle" => 2, "savanna" => 3, "snow" => 4, "snowy" => 4, "swamp" => 5, "taiga" => 6];

	public function onResident(VillageResidentEvent $event) : void{
		$pos = $event->position;
		$world = $pos->getWorld();
		$box = new AxisAlignedBB($pos->x - 0.3, $pos->y, $pos->z - 0.3, $pos->x + 0.3, $pos->y + 1.9, $pos->z + 0.3);
		if(!$world->getBlock($pos->down())->isSolid() || $world->getBlockCollisionBoxes($box) !== []){
			return;
		}
		foreach($world->getNearbyEntities($box) as $other){
			if($other instanceof Resident || $other instanceof ZombieResident){
				return;
			}
		}
		$nbt = CompoundTag::create()
			->setInt("Outfit", self::OUTFITS[$event->biome] ?? 0)
			->setInt("Job", Profession::fromName($event->profession))
			->setInt("Age", $event->age);
		$location = Location::fromObject($pos, $world, (float) mt_rand(0, 359));
		$entity = $event->zombie ? new ZombieResident($location, $nbt) : new Resident($location, $nbt);
		$entity->spawnToAll();
	}
}
