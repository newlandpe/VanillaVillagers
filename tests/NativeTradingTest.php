<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\Tests;

use Generator;
use Golem\Attribute\FreshWorld;
use Golem\Golem;
use Golem\TestCase;
use Newlandpe\VanillaVillagers\entity\Resident;
use Newlandpe\VanillaVillagers\trading\TradeOffer;
use Newlandpe\VanillaVillagers\trading\TradePayment;
use Newlandpe\VanillaVillagers\trading\TradeRequestProcessor;
use Newlandpe\VanillaVillagers\trading\TradeSession;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Location;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\ContainerClosePacket;
use pocketmine\network\mcpe\protocol\ItemStackRequestPacket;
use pocketmine\network\mcpe\protocol\ItemStackResponsePacket;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\FullContainerName;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftingConsumeInputStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftRecipeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequest;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestSlotInfo;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\PlaceStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\SwapStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\TakeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponse;
use pocketmine\network\mcpe\protocol\types\inventory\UIInventorySlotOffset;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\network\mcpe\protocol\UpdateTradePacket;

#[FreshWorld]
final class NativeTradingTest extends VillagerTestCase{

	private function tradeSlot1() : ItemStackRequestSlotInfo{
		$slot = array_key_first(UIInventorySlotOffset::TRADE2_INGREDIENT) ?? 4;
		return new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::TRADE2_INGREDIENT1), $slot, 0);
	}

	private function invSlot(VillagerTestPlayer $golem, int $slot) : ItemStackRequestSlotInfo{
		$inv = $golem->player()->getInventory();
		$stackId = $golem->player()->getNetworkSession()->getInvManager()?->getItemStackInfo($inv, $slot)?->getStackId() ?? 0;
		return new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::INVENTORY), $slot, $stackId);
	}

	private function createdOutputSlot() : ItemStackRequestSlotInfo{
		return new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::CREATED_OUTPUT), 50, 0);
	}

	public function testBuildResponseAndOfferPacketAndPaymentHelpers() : void{
		$emerald = VanillaItems::EMERALD()->setCount(4);
		$response = TradeRequestProcessor::buildResponse(42, [
			ContainerUIIds::INVENTORY => [9 => [VanillaItems::AIR(), 77]],
			ContainerUIIds::TRADE2_INGREDIENT1 => [4 => [$emerald, 1000001]],
			ContainerUIIds::CREATED_OUTPUT => [50 => [VanillaItems::BREAD(), 999]],
		]);
		$this->assertSame(ItemStackResponse::RESULT_OK, $response->getResult());
		$this->assertSame(42, $response->getRequestId());
		$containers = $response->getContainerInfos();
		$this->assertCount(2, $containers);

		$byContainer = [];
		foreach($containers as $info){
			$byContainer[$info->getContainerName()->getContainerId()] = $info->getSlots();
		}
		$invSlot = $byContainer[ContainerUIIds::INVENTORY][0];
		$this->assertSame(9, $invSlot->getSlot());
		$this->assertSame(0, $invSlot->getCount());
		$this->assertSame(0, $invSlot->getItemStackId());
		$paySlot = $byContainer[ContainerUIIds::TRADE2_INGREDIENT1][0];
		$this->assertSame(4, $paySlot->getSlot());
		$this->assertSame(4, $paySlot->getCount());
		$this->assertSame(1000001, $paySlot->getItemStackId());

		// TradePayment::stage checks
		$one = VanillaItems::EMERALD()->setCount(1);
		$three = VanillaItems::EMERALD()->setCount(3);
		$stagedEmpty = TradePayment::stage(VanillaItems::AIR(), $three, 2);
		$this->assertNotNull($stagedEmpty);
		$this->assertSame(2, $stagedEmpty->getCount());
		$this->assertSame(4, TradePayment::stage($one, $three, 3)?->getCount());
		$this->assertNull(TradePayment::stage($one, VanillaItems::BREAD(), 1));
		$this->assertNull(TradePayment::stage(VanillaItems::EMERALD()->setCount(63), $three, 2));
		$this->assertNull(TradePayment::stage(VanillaItems::AIR(), $one, 2));
		$this->assertNull(TradePayment::stage(VanillaItems::AIR(), VanillaItems::IRON_SWORD()->setCount(2), 2));

		// TradeOffer::createPacket checks
		$world = $this->world();
		$resident = new Resident(
			new Location(0.5, 64.0, 0.5, $world, 0.0, 0.0),
			CompoundTag::create()->setInt("Job", 1)->setInt("Buy", 12)->setInt("Sell", 10)
		);
		$pk = TradeOffer::createPacket($resident, 555);
		$this->assertSame(101, $pk->windowId);
		$this->assertSame(WindowTypes::TRADING, $pk->windowType);
		$this->assertSame($resident->getId(), $pk->traderActorUniqueId);
		$this->assertSame(555, $pk->playerActorUniqueId);
		$recipes = $pk->offers->getRoot()->getListTag("Recipes")?->getValue() ?? [];
		$this->assertCount(2, $recipes);
		$this->assertSame(1, $recipes[0]->getInt("netId"));
		$this->assertSame(2, $recipes[1]->getInt("netId"));
		$this->assertSame(0, $recipes[0]->getInt("uses"));
		$this->assertSame(2, $recipes[1]->getInt("uses"));
		$resident->close();
	}

	public function testTradeSessionStateAndRollback() : Generator{
		$steve = yield $this->spawnPlayer("Steve");
		$resident = new Resident(
			new Location(0.5, 64.0, 0.5, $this->world(), 0.0, 0.0),
			CompoundTag::create()->setInt("Job", 1)
		);
		$session = new TradeSession($steve->player(), $resident);
		$session->setPayment(0, VanillaItems::EMERALD()->setCount(5));
		$id0 = $session->getPaymentStackId(0);
		$this->assertGreaterThan(1_000_000, $id0);
		$this->assertTrue($session->hasPayment(VanillaItems::EMERALD(), 5));
		$this->assertFalse($session->hasPayment(VanillaItems::EMERALD(), 6));

		$snapshot = $session->snapshot();
		$session->swapPayments(0, 1);
		$this->assertTrue($session->getPayment(0)->isNull());
		$this->assertSame(0, $session->getPaymentStackId(0));
		$this->assertSame(5, $session->getPayment(1)->getCount());
		$this->assertSame($id0, $session->getPaymentStackId(1));

		$this->assertTrue($session->consumePayment(1, 2));
		$this->assertSame(3, $session->getPayment(1)->getCount());
		$this->assertFalse($session->consumePayment(1, 4));

		$session->restore($snapshot);
		$this->assertSame(5, $session->getPayment(0)->getCount());
		$this->assertSame($id0, $session->getPaymentStackId(0));
		$this->assertSame(0, $session->consumeMatchingPayment(VanillaItems::EMERALD(), 3));
		$this->assertSame(2, $session->getPayment(0)->getCount());
		$resident->close();
	}

	public function testEndToEndTradingFlowAndRefund() : Generator{
		$world = $this->world();
		$this->prepareChunks($world, -2, 6, -2, 6, 63, 68);
		$steve = yield $this->spawnPlayer("Steve");
		$steve->teleport(new Vector3(2.5, 64.0, 3.5));

		$resident = new Resident(
			new Location(2.5, 64.0, 2.5, $world, 0.0, 0.0),
			CompoundTag::create()->setInt("Job", 1) // Farmer: slot 0 = 20 wheat -> 1 emerald
		);
		$resident->spawnToAll();

		$inv = $steve->player()->getInventory();
		$inv->setItem(0, VanillaItems::WHEAT()->setCount(20));
		yield $this->wait(1);

		// Open merchant UI
		$steve->clearPackets();
		$this->assertTrue($steve->interactEntity($resident));
		$this->assertPacketSentTo($steve, UpdateTradePacket::class, fn(UpdateTradePacket $pk) : bool =>
			$pk->windowId === TradeOffer::WINDOW_ID && $pk->traderActorUniqueId === $resident->getId()
		);

		// 1. Stage 20 wheat into TRADE2_INGREDIENT1
		$steve->clearPackets();
		$steve->sendPacket(ItemStackRequestPacket::create([
			new ItemStackRequest(1, [
				new PlaceStackRequestAction(20, $this->invSlot($steve, 0), $this->tradeSlot1()),
			], [], 0),
		]));
		$responses = $steve->packets(ItemStackResponsePacket::class);
		$this->assertCount(1, $responses);
		$res1 = $responses[0]->getResponses()[0];
		$this->assertSame(ItemStackResponse::RESULT_OK, $res1->getResult());
		$this->assertTrue($inv->getItem(0)->isNull(), "player slot cleared after staging payment");
		$containerIds = array_map(fn($c) => $c->getContainerName()->getContainerId(), $res1->getContainerInfos());
		$this->assertContains(ContainerUIIds::INVENTORY, $containerIds);
		$this->assertContains(ContainerUIIds::TRADE2_INGREDIENT1, $containerIds);

		// 2. Complete farmer offer #1 (recipe netId 1: 20 wheat -> 1 emerald)
		$steve->clearPackets();
		$steve->sendPacket(ItemStackRequestPacket::create([
			new ItemStackRequest(2, [
				new CraftRecipeStackRequestAction(1, 1),
				new CraftingConsumeInputStackRequestAction(20, $this->tradeSlot1()),
				new TakeStackRequestAction(1, $this->createdOutputSlot(), $this->invSlot($steve, 1)),
			], [], 0),
		]));
		$res2 = $steve->packets(ItemStackResponsePacket::class)[0]->getResponses()[0];
		$this->assertSame(ItemStackResponse::RESULT_OK, $res2->getResult());
		$this->assertTrue($inv->getItem(1)->equalsExact(VanillaItems::EMERALD()), "player received emerald reward");
		$this->assertTrue($resident->hasTraded());
		$this->assertSame(11, $resident->stock(0));
		$this->assertPacketSentTo($steve, UpdateTradePacket::class);

		// 3. Stage wheat again, then send invalid request -> RESULT_ERROR and rollback
		$inv->setItem(2, VanillaItems::WHEAT()->setCount(5));
		yield $this->wait(1);
		$steve->sendPacket(ItemStackRequestPacket::create([
			new ItemStackRequest(3, [
				new SwapStackRequestAction($this->invSlot($steve, 2), $this->tradeSlot1()),
			], [], 0),
		]));
		$this->assertTrue($inv->getItem(2)->isNull());

		$steve->clearPackets();
		$steve->sendPacket(ItemStackRequestPacket::create([
			new ItemStackRequest(4, [
				new CraftRecipeStackRequestAction(1, 1), // only 5 wheat staged, needs 20
			], [], 0),
		]));
		$res4 = $steve->packets(ItemStackResponsePacket::class)[0]->getResponses()[0];
		$this->assertSame(ItemStackResponse::RESULT_ERROR, $res4->getResult());

		// 4. Close trading window -> refunds the 5 staged wheat and echoes ContainerClosePacket
		$steve->clearPackets();
		$steve->sendPacket(ContainerClosePacket::create(TradeOffer::WINDOW_ID, WindowTypes::TRADING, false));
		$owned = 0;
		foreach($inv->getContents() as $item){
			if($item->equals(VanillaItems::WHEAT())){
				$owned += $item->getCount();
			}
		}
		$this->assertSame(5, $owned, "staged wheat refunded on close");
		$this->assertPacketSentTo($steve, ContainerClosePacket::class, fn(ContainerClosePacket $pk) : bool =>
			$pk->windowId === TradeOffer::WINDOW_ID
		);
	}
}
