<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\entity;

use pocketmine\block\Liquid;
use pocketmine\math\Vector3;

/** Short, bounded walks. Keep vanilla collisions and avoid drops and water. */
trait Walker{
	private ?Vector3 $destination = null;
	private int $walkTicks = 0;

	private function walk(?Vector3 $target, int $ticks) : void{
		$this->destination = $target;
		$this->walkTicks = $ticks;
	}

	private function step(int $elapsed) : void{
		$target = $this->destination;
		if(!$this->hasGravity() || $target === null || ($this->walkTicks -= $elapsed) <= 0){
			return;
		}
		$x = $target->x - $this->location->x;
		$z = $target->z - $this->location->z;
		$length = hypot($x, $z);
		if($length < 0.75){
			$this->walkTicks = 0;
			return;
		}
		$x /= $length;
		$z /= $length;
		$next = $this->location->add($x * 0.6, 0.1, $z * 0.6)->floor();
		$world = $this->getWorld();
		if(!$world->isChunkLoaded($next->getFloorX() >> 4, $next->getFloorZ() >> 4)){
			return;
		}
		$floor = $world->getBlock($next->down());
		$feet = $world->getBlock($next);
		if($feet instanceof Liquid || $floor instanceof Liquid || (!$floor->isSolid() && !$world->getBlock($next->down(2))->isSolid())){
			$this->walkTicks = 0;
			return;
		}
		if($this->isOnGround() && $feet->isSolid()){
			if($world->getBlock($next->up())->isSolid() || $world->getBlock($next->up(2))->isSolid()){
				$this->walkTicks = 0;
				return;
			}
			$this->jump();
		}
		$this->setRotation(rad2deg(atan2(-$x, $z)), 0.0);
		$this->motion = new Vector3($x * 0.12, $this->motion->y, $z * 0.12);
		$this->setForceMovementUpdate();
	}
}
