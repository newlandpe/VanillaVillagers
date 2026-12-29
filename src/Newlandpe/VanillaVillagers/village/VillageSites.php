<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\village;

use Newlandpe\VanillaVillagers\entity\Resident;
use pocketmine\block\Bed;
use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\math\Vector3;
use pocketmine\world\World;

final class VillageSites{

	/** @return array{?Vector3, ?Vector3} nearest free bed head and workstation */
	public static function find(Resident $resident, bool $wantBed, bool $wantJob) : array{
		$world = $resident->getWorld();
		$origin = $resident->getPosition()->floor();
		$claimed = [];
		foreach($world->getNearbyEntities($resident->getBoundingBox()->expandedCopy(36, 16, 36)) as $other){
			if($other instanceof Resident && $other->isAlive()){
				foreach([$other->bed(), $other->workplace()] as $site){
					if($site !== null){
						$claimed[World::blockHash($site->getFloorX(), $site->getFloorY(), $site->getFloorZ())] = true;
					}
				}
			}
		}

		$bed = $job = null;
		$bedDistance = $jobDistance = PHP_INT_MAX;
		$minY = max($world->getMinY(), $origin->getFloorY() - 3);
		$maxY = min($world->getMaxY() - 1, $origin->getFloorY() + 3);
		// Read palette IDs directly. Never load a neighbouring chunk just to find work.
		for($x = $origin->getFloorX() - 10; $x <= $origin->getFloorX() + 10; ++$x){
			for($z = $origin->getFloorZ() - 10; $z <= $origin->getFloorZ() + 10; ++$z){
				$chunk = $world->getChunk($x >> 4, $z >> 4);
				if($chunk === null){
					continue;
				}
				for($y = $minY; $y <= $maxY; ++$y){
					$id = $chunk->getBlockStateId($x & 15, $y, $z & 15) >> Block::INTERNAL_STATE_DATA_BITS;
					if($id === BlockTypeIds::AIR || isset($claimed[World::blockHash($x, $y, $z)])){
						continue;
					}
					if($wantBed && $id === BlockTypeIds::BED){
						$block = $world->getBlockAt($x, $y, $z);
						if($block instanceof Bed && $block->isHeadPart() && !$block->isOccupied() && $block->getOtherHalf() !== null){
							$pos = new Vector3($x, $y, $z);
							if(($d = $pos->distanceSquared($origin)) < $bedDistance){
								$bed = $pos;
								$bedDistance = $d;
							}
						}
					}elseif($wantJob && ($profession = Profession::at($id)) !== Profession::NONE){
						if($resident->hasTraded() && $profession !== $resident->getProfession()){
							continue;
						}
						$pos = new Vector3($x, $y, $z);
						if(($d = $pos->distanceSquared($origin)) < $jobDistance){
							$job = $pos;
							$jobDistance = $d;
						}
					}
				}
			}
		}
		return [$bed, $job];
	}
}
