<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\Tests;

use Generator;
use Golem\Attribute\FreshWorld;
use Golem\TestCase;
use Newlandpe\VanillaVillagers\entity\Resident;
use Newlandpe\VanillaVillagers\entity\ZombieResident;
use Newlandpe\VanillaVillagers\village\Profession;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\EntityFactory;
use pocketmine\entity\Location;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\world\World;

#[FreshWorld]
final class ResidentEntityTest extends VillagerTestCase{

	private function buildArea(World $world) : void{
		$this->prepareChunks($world, -4, 12, -4, 12, 63, 68);
	}

	private function placeBed(World $world, int $x, int $y, int $z) : void{
		$world->setBlockAt($x, $y, $z, VanillaBlocks::BED()->setFacing(Facing::SOUTH)->setHead(false), false);
		$world->setBlockAt($x, $y, $z + 1, VanillaBlocks::BED()->setFacing(Facing::SOUTH)->setHead(true), false);
	}

	public function testResidentAndZombieNbtRoundTrip() : void{
		$world = $this->world();
		$this->buildArea($world);

		$resident = new Resident(
			new Location(2.5, 64.0, 2.5, $world, 0.0, 0.0),
			CompoundTag::create()
				->setInt("Outfit", 3)
				->setInt("Job", 5)
				->setInt("Age", 0)
				->setByte("Traded", 1)
				->setByte("Fed", 1)
				->setInt("Buy", 10)
				->setInt("Sell", 8)
				->setInt("Restock", 500)
				->setTag("bed", CompoundTag::create()->setInt("x", 1)->setInt("y", 64)->setInt("z", 1))
				->setTag("work", CompoundTag::create()->setInt("x", 3)->setInt("y", 64)->setInt("z", 1))
		);
		$nbt = $resident->saveNBT();
		$resident->close();

		$copy = EntityFactory::getInstance()->createFromData($world, $nbt);
		$this->assertInstanceOf(Resident::class, $copy);
		$this->assertSame(5, $copy->getProfession());
		$this->assertTrue($copy->hasTraded());
		$this->assertSame(10, $copy->stock(0));
		$this->assertSame(8, $copy->stock(1));
		$this->assertTrue($copy->canTrade());
		$this->assertEquals(new Vector3(1, 64, 1), $copy->bed());
		$this->assertEquals(new Vector3(3, 64, 1), $copy->workplace());
		$this->assertSame(3, $copy->saveNBT()->getInt("Outfit"));
		$this->assertSame(1, $copy->saveNBT()->getByte("Fed"));
		$this->assertSame(500, $copy->saveNBT()->getInt("Restock"));
		$copy->close();

		$zombie = new ZombieResident(
			new Location(4.5, 64.0, 2.5, $world, 0.0, 0.0),
			CompoundTag::create()->setInt("Outfit", 2)->setInt("Job", 9)
		);
		$zNbt = $zombie->saveNBT();
		$zombie->close();

		$zCopy = EntityFactory::getInstance()->createFromData($world, $zNbt);
		$this->assertInstanceOf(ZombieResident::class, $zCopy);
		$this->assertSame(2, $zCopy->saveNBT()->getInt("Outfit"));
		$this->assertSame(9, $zCopy->saveNBT()->getInt("Job"));
		$zCopy->close();
	}

	public function testBabyResidentCannotTradeAndHasHalfScale() : void{
		$world = $this->world();
		$this->buildArea($world);

		$baby = new Resident(
			new Location(2.5, 64.0, 2.5, $world, 0.0, 0.0),
			CompoundTag::create()->setInt("Outfit", 1)->setInt("Job", 1)->setInt("Age", -24000)
		);
		$this->assertTrue($baby->isBaby());
		$this->assertSame(Profession::NONE, $baby->getProfession());
		$this->assertFalse($baby->canTrade());
		$this->assertEquals(0.5, $baby->getScale());
		$baby->close();
	}

	public function testWorkstationAndBedClaimingRespectsTradedLock() : void{
		$world = $this->world();
		$this->buildArea($world);
		$this->placeBed($world, 0, 64, 0);
		$this->placeBed($world, 2, 64, 0);
		$world->setBlockAt(0, 64, 4, VanillaBlocks::LECTERN(), false);
		$world->setBlockAt(2, 64, 4, VanillaBlocks::BARREL(), false);

		$r1 = new Resident(new Location(1.5, 64.0, 2.5, $world, 0.0, 0.0), CompoundTag::create());
		$r1->spawnToAll();
		$r1->refreshSites();
		$this->assertNotNull($r1->bed());
		$this->assertNotNull($r1->workplace());
		$job1 = $r1->getProfession();
		$this->assertTrue($job1 === 5 || $job1 === 2);

		$r2 = new Resident(new Location(1.5, 64.0, 2.5, $world, 0.0, 0.0), CompoundTag::create());
		$r2->spawnToAll();
		$r2->refreshSites();
		$this->assertNotNull($r2->bed());
		$this->assertNotNull($r2->workplace());
		$this->assertNotSame($r1->bed()?->asVector3(), $r2->bed()?->asVector3());
		$this->assertNotSame($r1->workplace()?->asVector3(), $r2->workplace()?->asVector3());

		// Untraded resident loses profession when workstation breaks
		$world->setBlock($r1->workplace(), VanillaBlocks::AIR());
		$r1->refreshSites();
		$this->assertNull($r1->workplace());
		$this->assertSame(Profession::NONE, $r1->getProfession());

		// Traded resident keeps profession even after workstation breaks
		$r2->recordTrade(0);
		$job2 = $r2->getProfession();
		$world->setBlock($r2->workplace(), VanillaBlocks::AIR());
		$r2->refreshSites();
		$this->assertNull($r2->workplace());
		$this->assertSame($job2, $r2->getProfession());
	}

	public function testFeedingBreadTriggersBreeding() : Generator{
		$world = $this->world();
		$this->buildArea($world);
		$world->setTime(6000);
		$this->placeBed($world, 0, 64, 0);
		$this->placeBed($world, 2, 64, 0);
		$this->placeBed($world, 4, 64, 0);

		$steve = yield $this->spawnPlayer("Steve");
		$steve->teleport(new Vector3(2.5, 64.0, 5.5));

		$r1 = new Resident(new Location(2.5, 64.0, 3.5, $world, 0.0, 0.0), CompoundTag::create());
		$r2 = new Resident(new Location(3.5, 64.0, 3.5, $world, 0.0, 0.0), CompoundTag::create());
		$r1->spawnToAll();
		$r2->spawnToAll();
		$r1->refreshSites();
		$r2->refreshSites();

		$steve->hold(VanillaItems::BREAD()->setCount(3));
		$this->assertTrue($steve->interactEntity($r1));
		$steve->hold(VanillaItems::BREAD()->setCount(3));
		$this->assertTrue($steve->interactEntity($r2));

		$searchProp = new \ReflectionProperty(Resident::class, "search");
		$thinkProp = new \ReflectionProperty(Resident::class, "think");
		$searchProp->setValue($r1, 0);
		$thinkProp->setValue($r1, 1);

		yield $this->waitUntil(function() use ($world) : bool{
			foreach($world->getEntities() as $entity){
				if($entity instanceof Resident && $entity->isBaby()){
					return true;
				}
			}
			return false;
		}, 40, "two fed villagers with a free bed breed a baby");
	}
}
