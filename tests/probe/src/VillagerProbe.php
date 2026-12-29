<?php

declare(strict_types=1);

use Newlandpe\CubiomesGenerator\event\VillageResidentEvent;
use Newlandpe\VanillaVillagers\Profession;
use Newlandpe\VanillaVillagers\NativeTrading;
use Newlandpe\VanillaVillagers\Resident;
use Newlandpe\VanillaVillagers\TradeOffer;
use Newlandpe\VanillaVillagers\TradePayment;
use Newlandpe\VanillaVillagers\ZombieResident;
use pocketmine\entity\EntityFactory;
use pocketmine\event\Listener;
use pocketmine\inventory\SimpleInventory;
use pocketmine\item\StringToItemParser;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use pocketmine\world\ChunkLoader;

final class VillagerProbe extends PluginBase implements Listener, ChunkLoader{
	private int $slots = 0;

	protected function onEnable() : void{
		$this->getServer()->getPluginManager()->registerEvents($this, $this);
		$this->getScheduler()->scheduleDelayedTask(new ClosureTask(fn() => $this->runTest()), 1);
	}

	public function onResident(VillageResidentEvent $event) : void{
		++$this->slots;
	}

	private function check(bool $ok, string $message) : void{
		if(!$ok){
			throw new RuntimeException($message);
		}
	}

	private function runTest() : void{
		$world = $this->getServer()->getWorldManager()->getDefaultWorld();
		$this->check($world->getSeed() === 8675309, "Use a disposable cubiomes world with seed 12345");
		$pending = 49;
		for($x = -197; $x <= -191; ++$x){
			for($z = 183; $z <= 189; ++$z){
				$world->registerChunkLoader($this, $x, $z);
				$world->orderChunkPopulation($x, $z, $this)->onCompletion(function() use (&$pending) : void{
					if(--$pending === 0){
						$this->getScheduler()->scheduleDelayedTask(new ClosureTask(fn() => $this->verify()), 2);
					}
				}, static function() : void{ throw new RuntimeException("Chunk population failed"); });
			}
		}
	}

	private function verify() : void{
		$world = $this->getServer()->getWorldManager()->getDefaultWorld();
		$count = 0;
		$jobs = [];
		foreach($world->getEntities() as $entity){
			if($entity instanceof Resident || $entity instanceof ZombieResident){
				++$count;
				if($entity instanceof Resident){
					$entity->refreshSites();
					$jobs[] = $entity->getProfession();
					if($entity->canTrade()){
						$entity->recordTrade(0);
						$packet = NativeTrading::createOfferPacket($entity, 123);
						$offers = $packet->offers->getRoot()->getListTag("Recipes")?->getValue() ?? [];
						$this->check($packet->windowType === \pocketmine\network\mcpe\protocol\types\inventory\WindowTypes::TRADING
							&& $packet->traderActorUniqueId === $entity->getId() && count($offers) === 2, "Native trade packet");
						$this->check($offers[0]->getInt("netId") === 1 && $offers[1]->getInt("netId") === 2
							&& $offers[0]->getCompoundTag("buyA") !== null && $offers[0]->getCompoundTag("sell") !== null
							&& $packet->offers->getEncodedNbt() !== "", "Native offer NBT serialization");
					}
				}
				$nbt = $entity->saveNBT();
				$entity->close();
				$copy = EntityFactory::getInstance()->createFromData($world, $nbt);
				$this->check($copy instanceof $entity && $copy->saveNBT()->getInt("Outfit") === $nbt->getInt("Outfit"), "NBT outfit");
				if($copy instanceof Resident){
					$this->check($copy->getProfession() === $nbt->getInt("Job") && $copy->stock(0) === $nbt->getInt("Buy"), "NBT trade");
				}
			}
		}
		$this->getLogger()->info("slots=$this->slots residents=$count jobs=" . implode(",", $jobs));
		$this->check($count > 0 && $this->slots === $count, "Missing residents");
		$emerald = \pocketmine\item\VanillaItems::EMERALD();
		$staged = TradePayment::stage(\pocketmine\item\VanillaItems::AIR(), $emerald, 1);
		$this->check($staged !== null && $staged->equalsExact($emerald), "Stage payment into empty merchant slot");
		foreach(Profession::JOBS as $id => [, $name]){
			$block = StringToItemParser::getInstance()->parse($name)->getBlock();
			$this->check(Profession::at($block->getTypeId()) === $id, $name);
			foreach([0, 1] as $slot){
				[$cost, $reward] = TradeOffer::items($id, $slot);
				$inventory = new SimpleInventory(1);
				$this->check(!TradeOffer::exchange($inventory, $cost, $reward), "Missing payment");
				$inventory->setItem(0, $cost);
				$this->check(TradeOffer::exchange($inventory, $cost, $reward) && $inventory->getItem(0)->equalsExact($reward), "Trade $name");
			}
		}
		$this->getLogger()->info("VILLAGER TEST PASSED");
		$this->getServer()->shutdown();
	}
}
