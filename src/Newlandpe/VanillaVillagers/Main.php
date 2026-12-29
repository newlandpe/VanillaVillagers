<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers;

use Newlandpe\CubiomesGenerator\event\VillageResidentEvent;
use Newlandpe\VanillaVillagers\entity\Resident;
use Newlandpe\VanillaVillagers\entity\ZombieResident;
use Newlandpe\VanillaVillagers\listener\PopulationListener;
use Newlandpe\VanillaVillagers\listener\TradeListener;
use Newlandpe\VanillaVillagers\village\Workstation;
use pocketmine\entity\EntityDataHelper;
use pocketmine\entity\EntityFactory;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\AsyncTask;

final class Main extends PluginBase{

	protected function onLoad() : void{
		Workstation::register();
		$pool = $this->getServer()->getAsyncPool();
		$pool->addWorkerStartHook(static function(int $worker) use ($pool) : void{
			$pool->submitTaskToWorker(new class extends AsyncTask{
				public function onRun() : void{
					Workstation::register();
				}
			}, $worker);
		});
		foreach([Resident::class, ZombieResident::class] as $class){
			EntityFactory::getInstance()->register($class,
				static fn(\pocketmine\world\World $world, CompoundTag $nbt) : \pocketmine\entity\Entity =>
					new $class(EntityDataHelper::parseLocation($nbt, $world), $nbt),
				["vanillavillagers:" . ($class === Resident::class ? "villager" : "zombie_villager")]
			);
		}
	}

	protected function onEnable() : void{
		TradeListener::initialize($trading = new TradeListener());
		$this->getServer()->getPluginManager()->registerEvents($trading, $this);
		if(class_exists(VillageResidentEvent::class)){
			$this->getServer()->getPluginManager()->registerEvents(new PopulationListener(), $this);
		}else{
			$this->getLogger()->warning("Install CubiomesGenerator with VillageResidentEvent to populate new villages.");
		}
	}
}
