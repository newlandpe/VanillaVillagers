<?php

declare(strict_types=1);

$pmSrc = getenv("PM_SRC");
if($pmSrc === false || $pmSrc === ""){
	fwrite(STDERR, "Set PM_SRC to PocketMine-MP phar or source root\n");
	exit(1);
}
require $pmSrc . "/vendor/autoload.php";

$prefix = "Newlandpe\\VanillaVillagers\\";
spl_autoload_register(static function(string $class) use ($prefix) : void{
	if(str_starts_with($class, $prefix)){
		$path = __DIR__ . "/../src/" . str_replace("\\", "/", $class) . ".php";
		if(is_file($path)){
			require $path;
		}
	}
});

use Newlandpe\VanillaVillagers\entity\Resident;
use Newlandpe\VanillaVillagers\trading\TradeOffer;
use Newlandpe\VanillaVillagers\trading\TradePayment;
use Newlandpe\VanillaVillagers\trading\TradeRequestProcessor;
use Newlandpe\VanillaVillagers\trading\TradeSession;
use Newlandpe\VanillaVillagers\village\Profession;
use pocketmine\inventory\SimpleInventory;
use pocketmine\item\VanillaItems;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponse;
use pocketmine\player\Player;

$passed = 0;
$failed = 0;

function check(bool $ok, string $label) : void{
	global $passed, $failed;
	if($ok){
		++$passed;
		echo "  ok   $label\n";
	}else{
		++$failed;
		echo "  FAIL $label\n";
	}
}

echo "-- TradeRequestProcessor::buildResponse\n";
$emerald = VanillaItems::EMERALD()->setCount(4);
$response = TradeRequestProcessor::buildResponse(42, [
	ContainerUIIds::INVENTORY => [
		9 => [VanillaItems::AIR(), 77],
	],
	ContainerUIIds::TRADE2_INGREDIENT1 => [
		4 => [$emerald, 1000001],
	],
	ContainerUIIds::CREATED_OUTPUT => [
		50 => [VanillaItems::BREAD(), 999],
	],
]);
check($response->getResult() === ItemStackResponse::RESULT_OK, "result is RESULT_OK");
check($response->getRequestId() === 42, "requestId preserved");
$containers = $response->getContainerInfos();
check(count($containers) === 2, "CREATED_OUTPUT is skipped and 2 containers returned");

$byContainer = [];
foreach($containers as $info){
	$byContainer[$info->getContainerName()->getContainerId()] = $info->getSlots();
}
check(isset($byContainer[ContainerUIIds::INVENTORY][0]), "INVENTORY slot info present");
$invSlot = $byContainer[ContainerUIIds::INVENTORY][0];
check($invSlot->getSlot() === 9 && $invSlot->getCount() === 0 && $invSlot->getItemStackId() === 0, "empty slot returns count=0 and stackId=0");

check(isset($byContainer[ContainerUIIds::TRADE2_INGREDIENT1][0]), "TRADE2_INGREDIENT1 slot info present");
$paySlot = $byContainer[ContainerUIIds::TRADE2_INGREDIENT1][0];
check($paySlot->getSlot() === 4 && $paySlot->getCount() === 4 && $paySlot->getItemStackId() === 1000001, "payment slot returns count=4 and stackId=1000001");

echo "-- TradeOffer::createPacket\n";
$entityRef = new ReflectionClass(\pocketmine\entity\Entity::class);
$residentRef = new ReflectionClass(Resident::class);
/** @var Resident $resident */
$resident = $residentRef->newInstanceWithoutConstructor();
$entityRef->getProperty("id")->setValue($resident, 777);
$entityRef->getProperty("closed")->setValue($resident, true);
$residentRef->getProperty("stock")->setValue($resident, [12, 10]);
(new ReflectionClass(\pocketmine\entity\Villager::class))->getProperty("profession")->setValue($resident, 1);

$pk = TradeOffer::createPacket($resident, 555);
check($pk->windowId === TradeOffer::WINDOW_ID && $pk->windowId === 101, "windowId is 101 (outside PMMP dynamic range)");
check($pk->windowType === WindowTypes::TRADING, "windowType is WindowTypes::TRADING");
check($pk->traderActorUniqueId === 777 && $pk->playerActorUniqueId === 555, "actor IDs match");
$recipes = $pk->offers->getRoot()->getListTag("Recipes")?->getValue() ?? [];
check(count($recipes) === 2, "packet contains 2 recipes");
check($recipes[0]->getInt("netId") === 1 && $recipes[1]->getInt("netId") === 2, "recipe netIds are 1 and 2");
check($recipes[0]->getCompoundTag("buyA") !== null && $recipes[0]->getCompoundTag("sell") !== null, "recipes contain buyA and sell");
check($recipes[0]->getInt("uses") === 0 && $recipes[1]->getInt("uses") === 2, "recipe uses reflect stock");

echo "-- TradePayment::stage\n";
$one = VanillaItems::EMERALD()->setCount(1);
$three = VanillaItems::EMERALD()->setCount(3);
$stagedEmpty = TradePayment::stage(VanillaItems::AIR(), $three, 2);
check($stagedEmpty !== null && $stagedEmpty->equals(VanillaItems::EMERALD()) && $stagedEmpty->getCount() === 2, "stage into empty slot takes requested count");
$stagedCombine = TradePayment::stage($one, $three, 3);
check($stagedCombine !== null && $stagedCombine->getCount() === 4, "stage combines matching items");
check(TradePayment::stage($one, VanillaItems::BREAD(), 1) === null, "stage rejects mismatched item");
check(TradePayment::stage(VanillaItems::EMERALD()->setCount(63), $three, 2) === null, "stage rejects overflow past max stack size");
check(TradePayment::stage(VanillaItems::AIR(), $one, 2) === null, "stage rejects count greater than incoming stack");
$overstackedSword = VanillaItems::IRON_SWORD()->setCount(2);
check(TradePayment::stage(VanillaItems::AIR(), $overstackedSword, 2) === null, "stage into empty slot rejects count past max stack size");

echo "-- TradeSession operations\n";
/** @var Player $player */
$playerRef = new ReflectionClass(Player::class);
$player = $playerRef->newInstanceWithoutConstructor();
$entityRef->getProperty("closed")->setValue($player, true);
$playerRef->getProperty("logger")->setValue($player, \GlobalLogger::get());
$session = new TradeSession($player, $resident);
$session->setPayment(0, VanillaItems::EMERALD()->setCount(5));
$id0 = $session->getPaymentStackId(0);
check($id0 > 1_000_000 && $session->getPayment(0)->getCount() === 5, "setPayment stores item and allocates stackId");
check($session->hasPayment(VanillaItems::EMERALD(), 5) && !$session->hasPayment(VanillaItems::EMERALD(), 6), "hasPayment checks count");
$snapshot = $session->snapshot();
$session->swapPayments(0, 1);
check($session->getPayment(0)->isNull() && $session->getPaymentStackId(0) === 0, "swapPayments clears source slot");
check($session->getPayment(1)->getCount() === 5 && $session->getPaymentStackId(1) === $id0, "swapPayments preserves stackId on destination slot");
check($session->consumePayment(1, 2) && $session->getPayment(1)->getCount() === 3, "consumePayment decrements payment");
check(!$session->consumePayment(1, 4), "consumePayment rejects insufficient count");
$session->restore($snapshot);
check($session->getPayment(0)->getCount() === 5 && $session->getPaymentStackId(0) === $id0 && $session->getPayment(1)->isNull(), "restore reverts payment state and stackIds");
check($session->consumeMatchingPayment(VanillaItems::EMERALD(), 3) === 0 && $session->getPayment(0)->getCount() === 2, "consumeMatchingPayment consumes from matching slot");

echo "-- TradeOffer::exchange across all professions\n";
$jobsOk = true;
foreach(Profession::JOBS as $id => [$name]){
	foreach([0, 1] as $slot){
		[$cost, $reward] = TradeOffer::items($id, $slot);
		$inv = new SimpleInventory(1);
		if(TradeOffer::exchange($inv, $cost, $reward)){
			$jobsOk = false;
			echo "  FAIL $name slot $slot succeeded without payment\n";
		}
		$inv->setItem(0, clone $cost);
		if(!TradeOffer::exchange($inv, $cost, $reward) || !$inv->getItem(0)->equalsExact($reward)){
			$jobsOk = false;
			echo "  FAIL $name slot $slot exchange mismatch\n";
		}
	}
}
check($jobsOk, "all 13 professions exchange both offers correctly");

echo "\n" . ($failed === 0 ? "ALL $passed TESTS PASSED\n" : "$failed FAILURE(S) out of " . ($passed + $failed) . "\n");
exit($failed === 0 ? 0 : 1);
