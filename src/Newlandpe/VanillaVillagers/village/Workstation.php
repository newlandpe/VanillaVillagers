<?php

declare(strict_types=1);

namespace Newlandpe\VanillaVillagers\village;

use pocketmine\block\BlockBreakInfo;
use pocketmine\block\BlockIdentifier;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\BlockTypeInfo;
use pocketmine\block\Opaque;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\data\bedrock\block\BlockStateNames as State;
use pocketmine\data\bedrock\block\convert\BlockStateReader;
use pocketmine\data\bedrock\block\convert\BlockStateWriter;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\StringToItemParser;
use pocketmine\world\format\io\GlobalBlockStateHandlers;

/** Job sites for cores which lack these blocks. Preserve Bedrock states across saves. */
final class Workstation extends Opaque{
	private const MOUNTS = ["standing", "hanging", "side", "multiple"];
	private int $state = 0;

	public function __construct(private readonly bool $composter){
		parent::__construct(new BlockIdentifier(BlockTypeIds::newId()), $composter ? "Composter" : "Grindstone",
			new BlockTypeInfo(new BlockBreakInfo(2.0)));
	}

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->boundedIntAuto(0, $this->composter ? 8 : 15, $this->state);
	}

	public static function register() : void{
		$parser = StringToItemParser::getInstance();
		foreach(["composter", "grindstone"] as $name){
			if($parser->parse($name) !== null){
				continue;
			}
			$block = new self($name === "composter");
			$id = "minecraft:" . $name;
			RuntimeBlockStateRegistry::getInstance()->register($block);
			GlobalBlockStateHandlers::getSerializer()->map($block, static function(self $b) use ($id) : BlockStateWriter{
				$out = BlockStateWriter::create($id);
				return $b->composter ? $out->writeInt(State::COMPOSTER_FILL_LEVEL, $b->state)
					: $out->writeInt(State::DIRECTION, $b->state & 3)->writeString(State::ATTACHMENT, self::MOUNTS[$b->state >> 2]);
			});
			GlobalBlockStateHandlers::getDeserializer()->map($id, static function(BlockStateReader $in) use ($block) : self{
				$b = clone $block;
				if($b->composter){
					$b->state = $in->readBoundedInt(State::COMPOSTER_FILL_LEVEL, 0, 8);
				}else{
					$mount = array_search($in->readString(State::ATTACHMENT), self::MOUNTS, true);
					$b->state = ((int) $mount << 2) | $in->readBoundedInt(State::DIRECTION, 0, 3);
				}
				return $b;
			});
			$parser->registerBlock($name, static fn() => clone $block);
		}
	}
}
