<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\Tests;

use Closure;
use Golem\Runtime\Coroutine\Deferred;
use Golem\Runtime\Network\NullPacketSender;
use Golem\TestCase;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Entity;
use pocketmine\entity\Skin;
use pocketmine\item\Item;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\compression\ZlibCompressor;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\handler\PacketHandler;
use pocketmine\network\mcpe\handler\PreSpawnPacketHandler;
use pocketmine\network\mcpe\handler\ResourcePacksPacketHandler;
use pocketmine\network\mcpe\handler\SpawnResponsePacketHandler;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\RequestChunkRadiusPacket;
use pocketmine\network\mcpe\protocol\ResourcePackClientResponsePacket;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use pocketmine\network\mcpe\protocol\SetLocalPlayerAsInitializedPacket;
use pocketmine\network\mcpe\protocol\types\ResourcePackClientResponseStatus;
use pocketmine\network\mcpe\StandardEntityEventBroadcaster;
use pocketmine\network\mcpe\StandardPacketBroadcaster;
use pocketmine\player\Player;
use pocketmine\player\PlayerInfo;
use pocketmine\scheduler\ClosureTask;
use pocketmine\scheduler\TaskHandler;
use pocketmine\Server;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use Ramsey\Uuid\Uuid;
use ReflectionMethod;
use ReflectionProperty;

abstract class VillagerTestCase extends TestCase{
	/** @var list<VillagerTestSession> */
	private array $sessions = [];
	/** @var TaskHandler<ClosureTask>|null */
	private ?TaskHandler $pumpTask = null;

	protected function prepareChunks(World $world, int $minX, int $maxX, int $minZ, int $maxZ, int $floorY = 63, int $clearTopY = 68) : void{
		for($cx = $minX >> 4; $cx <= $maxX >> 4; ++$cx){
			for($cz = $minZ >> 4; $cz <= $maxZ >> 4; ++$cz){
				if($world->getChunk($cx, $cz) === null){
					$world->setChunk($cx, $cz, new Chunk([], true));
				}
			}
		}
		for($x = $minX; $x <= $maxX; ++$x){
			for($z = $minZ; $z <= $maxZ; ++$z){
				$world->setBlockAt($x, $floorY, $z, VanillaBlocks::STONE(), false);
				for($y = $floorY + 1; $y <= $clearTopY; ++$y){
					$world->setBlockAt($x, $y, $z, VanillaBlocks::AIR(), false);
				}
			}
		}
	}

	/** @return Deferred<VillagerTestPlayer> */
	protected function spawnPlayer(string $name = "Steve") : Deferred{
		$server = $this->server();
		/** @var Deferred<VillagerTestPlayer> $deferred */
		$deferred = new Deferred();
		$session = null;
		$session = new VillagerTestSession($server, static function() use (&$session, $deferred) : void{
			/** @var VillagerTestSession $session */
			$player = $session->getPlayer();
			if($player === null){
				$deferred->reject(new \RuntimeException("Simulated player spawned without Player instance"));
				return;
			}
			$deferred->resolve(new VillagerTestPlayer($player, $session));
		});
		$this->sessions[] = $session;
		if($this->pumpTask === null){
			$this->pumpTask = $this->plugin()->getScheduler()->scheduleRepeatingTask(new ClosureTask(function() : void{
				foreach($this->sessions as $s){
					if($s->isConnected()){
						$s->pump();
					}
				}
			}), 1);
		}
		$session->login(new PlayerInfo($name, Uuid::uuid4(), new Skin("Standard_Custom", str_repeat("\x7c\x87\x94\xff", 64 * 64)), "en_US", []));
		return $deferred;
	}

	/**
	 * @template P of ClientboundPacket
	 * @param class-string<P> $class
	 * @param (Closure(P): bool)|null $filter
	 */
	protected function assertPacketSentTo(VillagerTestPlayer $player, string $class, ?Closure $filter = null, string $message = "") : void{
		$packets = $player->packets($class);
		$matching = $filter === null ? $packets : array_filter($packets, $filter);
		$short = substr($class, (int) strrpos($class, "\\") + 1);
		$this->check(
			$matching !== [],
			$message ?: ($packets === [] ? "Player never received $short" : "Player received " . count($packets) . " $short, none matching filter")
		);
	}

	protected function tearDown() : void{
		if($this->pumpTask !== null){
			$this->pumpTask->cancel();
			$this->pumpTask = null;
		}
		foreach($this->sessions as $session){
			$player = $session->getPlayer();
			if($player !== null && $player->isConnected()){
				$player->disconnect("Test finished");
			}elseif($session->isConnected()){
				$session->disconnect("Test finished");
			}
		}
		$this->sessions = [];
	}
}

final class VillagerTestPlayer{
	public function __construct(
		private readonly Player $player,
		private readonly VillagerTestSession $session
	){}

	public function player() : Player{ return $this->player; }
	public function session() : VillagerTestSession{ return $this->session; }

	public function sendPacket(ServerboundPacket $packet) : void{
		$writer = new ByteBufferWriter();
		$packet->encode($writer);
		$this->session->handleDataPacket($packet, $writer->getData());
	}

	/**
	 * @template P of ClientboundPacket
	 * @param class-string<P>|null $class
	 * @return ($class is null ? list<ClientboundPacket> : list<P>)
	 */
	public function packets(?string $class = null) : array{
		return $this->session->packets($class);
	}

	public function clearPackets() : void{
		$this->session->clearPackets();
	}

	public function teleport(Vector3 $pos) : void{
		$this->player->teleport($pos);
	}

	public function hold(Item $item) : void{
		$this->player->getInventory()->setItemInHand($item);
	}

	public function interactEntity(Entity $entity) : bool{
		$clickPos = $entity->getPosition()->add(0, $entity->getSize()->getHeight() / 2, 0);
		$this->player->lookAt($clickPos);
		return $this->player->interactEntity($entity, $clickPos);
	}
}

final class VillagerTestSession extends NetworkSession{
	/** @var list<ServerboundPacket> */
	private array $outgoing = [];
	/** @var list<ClientboundPacket> */
	private array $recorded = [];
	/** @var (Closure(): void)|null */
	private ?Closure $onSpawned;

	/** @param Closure(): void $onSpawned */
	public function __construct(Server $server, Closure $onSpawned){
		$this->onSpawned = $onSpawned;
		$typeConverter = TypeConverter::getInstance();
		$broadcaster = new StandardPacketBroadcaster($server);
		parent::__construct(
			$server,
			$server->getNetwork()->getSessionManager(),
			PacketPool::getInstance(),
			new NullPacketSender(),
			$broadcaster,
			new StandardEntityEventBroadcaster($broadcaster, $typeConverter),
			ZlibCompressor::getInstance(),
			$typeConverter,
			"127.0.0.1",
			19132
		);
	}

	public function login(PlayerInfo $info) : void{
		(new ReflectionProperty(NetworkSession::class, "info"))->setValue($this, $info);
		(new ReflectionMethod(NetworkSession::class, "onServerLoginSuccess"))->invoke($this);
	}

	public function setHandler(?PacketHandler $handler) : void{
		parent::setHandler($handler);
		if($handler instanceof ResourcePacksPacketHandler){
			$status = defined(ResourcePackClientResponsePacket::class . "::STATUS_COMPLETED")
				? constant(ResourcePackClientResponsePacket::class . "::STATUS_COMPLETED")
				: ResourcePackClientResponseStatus::COMPLETED;
			$this->outgoing[] = ResourcePackClientResponsePacket::create($status, []);
		}elseif($handler instanceof PreSpawnPacketHandler){
			$this->outgoing[] = RequestChunkRadiusPacket::create(4, 4);
		}elseif($handler instanceof SpawnResponsePacketHandler){
			$this->outgoing[] = SetLocalPlayerAsInitializedPacket::create($this->getPlayer()?->getId() ?? 0);
		}elseif($handler instanceof InGamePacketHandler && $this->onSpawned !== null){
			$cb = $this->onSpawned;
			$this->onSpawned = null;
			$cb();
		}
	}

	public function pump() : void{
		$packets = $this->outgoing;
		$this->outgoing = [];
		foreach($packets as $packet){
			if(!$this->isConnected()){
				return;
			}
			$writer = new ByteBufferWriter();
			$packet->encode($writer);
			$this->handleDataPacket($packet, $writer->getData());
		}
	}

	public function sendDataPacket(ClientboundPacket $packet, bool $immediate = false) : bool{
		$this->recorded[] = $packet;
		if($packet instanceof NetworkStackLatencyPacket && $packet->needResponse){
			$this->outgoing[] = NetworkStackLatencyPacket::response(intdiv($packet->timestamp, 1_000_000));
		}
		return parent::sendDataPacket($packet, $immediate);
	}

	/**
	 * @template P of ClientboundPacket
	 * @param class-string<P>|null $class
	 * @return ($class is null ? list<ClientboundPacket> : list<P>)
	 */
	public function packets(?string $class = null) : array{
		if($class === null){
			return $this->recorded;
		}
		return array_values(array_filter($this->recorded, static fn(ClientboundPacket $p) : bool => $p instanceof $class));
	}

	public function clearPackets() : void{
		$this->recorded = [];
	}
}
