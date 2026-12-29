<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\Tests;

use Golem\TestCase;
use Newlandpe\VanillaVillagers\trading\TradeOffer;
use Newlandpe\VanillaVillagers\village\Profession;
use Newlandpe\VanillaVillagers\village\Workstation;
use pocketmine\inventory\SimpleInventory;
use pocketmine\item\StringToItemParser;
use pocketmine\world\format\io\GlobalBlockStateHandlers;

final class ProfessionAndWorkstationTest extends TestCase{

	public function testWorkstationsRegisteredAndRoundTrip() : void{
		Workstation::register(); // idempotent check
		$parser = StringToItemParser::getInstance();
		foreach(["composter", "grindstone"] as $name){
			$item = $parser->parse($name);
			$this->assertNotNull($item, "$name is registered in StringToItemParser");
			$block = $item->getBlock();
			$state = GlobalBlockStateHandlers::getSerializer()->serialize($block->getStateId());
			$this->assertSame($block->getStateId(), GlobalBlockStateHandlers::getDeserializer()->deserialize($state));
		}
	}

	public function testAllProfessionsResolveByNameAndWorkstation() : void{
		$this->assertCount(13, Profession::JOBS);
		$this->assertSame(Profession::NITWIT, Profession::fromName("nitwit"));
		$this->assertSame(Profession::NONE, Profession::fromName("unknown"));

		$parser = StringToItemParser::getInstance();
		foreach(Profession::JOBS as $id => [$name, $workstationName]){
			$this->assertSame($id, Profession::fromName($name), "fromName($name)");
			$item = $parser->parse($workstationName);
			$this->assertNotNull($item, "Workstation item exists: $workstationName");
			$this->assertSame($id, Profession::at($item->getBlock()->getTypeId()), "Profession::at($workstationName)");
		}
	}

	public function testAllProfessionsExchangeBothOffers() : void{
		foreach(Profession::JOBS as $id => [$name]){
			foreach([0, 1] as $slot){
				[$cost, $reward] = TradeOffer::items($id, $slot);
				$inv = new SimpleInventory(1);
				$this->assertFalse(TradeOffer::exchange($inv, $cost, $reward), "$name slot $slot rejects empty payment");
				$inv->setItem(0, clone $cost);
				$this->assertTrue(TradeOffer::exchange($inv, $cost, $reward), "$name slot $slot succeeds with exact payment");
				$this->assertTrue($inv->getItem(0)->equalsExact($reward), "$name slot $slot gives exact reward");
			}
		}
	}
}
