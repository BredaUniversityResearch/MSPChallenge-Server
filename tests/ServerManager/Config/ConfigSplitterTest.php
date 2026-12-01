<?php

namespace App\Tests\ServerManager\Config;

use App\Domain\Config\ConfigParents;
use App\Domain\Config\Merge\RegionConfigMerger;
use App\Domain\Config\Split\ConfigSplitter;
use App\Domain\Config\Split\ConfigValues;
use App\Domain\Config\Split\GenericNameRegistry;

class ConfigSplitterTest extends ConfigTestCase
{
    /**
     * A complete config with the layers Countries, Ports and Wind Farms, prefixed with the config's name.
     */
    private static function configFor(string $prefix, array $datamodel = []): \stdClass
    {
        $config = ConfigFactory::config([
            ConfigFactory::layer($prefix . '_Countries', 'Countries'),
            ConfigFactory::layer($prefix . '_Ports', 'Ports'),
            ConfigFactory::layer($prefix . '_Wind', 'Wind Farms'),
        ], $datamodel);
        if ($config->datamodel->SEL instanceof \stdClass) {
            $config->datamodel->SEL->country_border_layer = $prefix . '_Countries';
        }
        return $config;
    }

    private static function layerNames(array $layers): array
    {
        return array_map(static fn(\stdClass $layer) => $layer->msp_config_generic_name, $layers);
    }

    public function testEveryLayerIsGenericAndOnlyDifferencesStayInTheRegion(): void
    {
        $a = ConfigFactory::config([
            ConfigFactory::layer('A_Countries', 'Countries', ['layer_tooltip' => 'shared']),
            ConfigFactory::layer('A_Ports', 'Ports', ['layer_editable' => 0]),
        ]);
        $b = ConfigFactory::config([
            ConfigFactory::layer('B_Countries', 'Countries', ['layer_tooltip' => 'shared']),
            ConfigFactory::layer('B_Ports', 'Ports', ['layer_editable' => 1]),
            ConfigFactory::layer('B_Only', 'Only B'),
        ]);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $this->assertSame(3, $result->genericLayerCount);
        $this->assertSame(2, $result->sharedLayerCount, 'used by 2 or more configs');
        $this->assertSame(
            ['Countries', 'OnlyB', 'Ports'],
            self::layerNames($result->generic->datamodel->meta),
            'all layers, also OnlyB that one config uses, sorted by generic name'
        );

        $countries = $result->generic->datamodel->meta[0];
        $this->assertSame('shared', $countries->layer_tooltip);
        $this->assertNull($countries->layer_info_properties);
        foreach (ConfigSplitter::REGION_LAYER_KEYS as $key) {
            $this->assertFalse(ConfigValues::has($countries, $key), "$key is region specific");
        }
        $this->assertSame(0, $result->generic->datamodel->meta[2]->layer_editable, 'a tie goes to the first config');
        $this->assertSame(
            'polygon',
            $result->generic->datamodel->meta[1]->layer_geotype,
            'OnlyB has all its values here'
        );

        $regionA = $result->regions['a/a']->datamodel->meta;
        $regionB = $result->regions['b/b']->datamodel->meta;
        $this->assertSame(
            [
                'msp_config_generic_name',
                'layer_name',
                'layer_download_from_geoserver',
                'layer_raster_minimum_value_cutoff',
                'layer_property_as_type'
            ],
            array_keys(get_object_vars($regionA[0])),
            'a layer without differences only keeps the region specific fields'
        );
        $this->assertSame('A_Countries', $regionA[0]->layer_name);
        $this->assertFalse(ConfigValues::has($regionA[1], 'layer_editable'));
        $only = $regionB[2]; // used by one config: generic too, so the entry only has what is the region's own
        $this->assertSame('OnlyB', $only->msp_config_generic_name);
        $this->assertSame('B_Only', $only->layer_name);
        $this->assertFalse(ConfigValues::has($only, 'layer_geotype'), 'it is in the generic layer');
        $this->assertFalse(ConfigValues::has($only, 'layer_width'));
        $this->assertSame(1, $regionB[1]->layer_editable);
        $this->assertSame(['layer_editable' => 1], $result->layerOverrides);
    }

    public function testLayersUsedByOneConfigAreGenericAndSectionsReferToThemByGenericName(): void
    {
        $a = self::configFor('A');
        $a->datamodel->SEL->shipping_lane_layers = ['A_Ports'];
        $b = self::configFor('B', ['restrictions' => ConfigFactory::restrictions([
            ConfigFactory::restriction('B_Countries', 'B_Only'),
        ])]);
        $b->datamodel->meta[] = ConfigFactory::layer('B_Only', 'Only B');
        $b->datamodel->SEL->shipping_lane_layers = ['B_Ports', 'B_Only'];

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $regionB = $result->regions['b/b']->datamodel;
        $this->assertSame(['Countries|OnlyB'], array_keys(get_object_vars($regionB->restrictions)));
        $entry = $regionB->restrictions->{'Countries|OnlyB'}[0];
        $this->assertSame('Countries', $entry->startlayer, 'a generic name');
        $this->assertSame('OnlyB', $entry->endlayer, 'also a generic name, although only this config has the layer');
        $this->assertSame(['OnlyB'], $regionB->simulation_settings->SEL->shipping_lane_layers);
        // the layer is in the generic config, the sections that refer to it are not: only one config has the layer
        $this->assertContains('OnlyB', self::layerNames($result->generic->datamodel->meta));
        $this->assertStringNotContainsString('OnlyB', json_encode($result->generic->datamodel->simulation_settings));
        $this->assertSame(['B_Only'], $result->generic->layer_names->OnlyB);
        $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions['b/b'], $b));
    }

    public function testTheGenericLayersAreInTheOrderOfTheirNamesWhateverTheOrderOfTheConfigs(): void
    {
        $a = ConfigFactory::config([
            ConfigFactory::layer('A_Ports', 'Ports'),
            ConfigFactory::layer('A_Countries', 'Countries'),
        ]);
        $b = ConfigFactory::config([
            ConfigFactory::layer('B_Zebra', 'Zebra'),
            ConfigFactory::layer('B_Countries', 'Countries'),
            ConfigFactory::layer('B_Ports', 'Ports'),
        ]);

        [$ab] = self::split(['a/a' => $a, 'b/b' => $b]);
        [$ba] = self::split(['b/b' => $b, 'a/a' => $a]);

        $this->assertSame(['Countries', 'Ports', 'Zebra'], self::layerNames($ab->generic->datamodel->meta));
        $this->assertSame(
            self::layerNames($ab->generic->datamodel->meta),
            self::layerNames($ba->generic->datamodel->meta)
        );
        $this->assertSame(
            ['A_Ports', 'A_Countries'],
            array_map(static fn($e) => $e->layer_name, $ab->regions['a/a']->datamodel->meta),
            'the order of the layers of a region is its own'
        );
    }

    public function testTheKeysOfALayerAreInAFixedOrder(): void
    {
        $a = ConfigFactory::config([ConfigFactory::layer('A_Countries', 'Countries', ['layer_tooltip' => 'x'])]);
        $b = ConfigFactory::config([ConfigFactory::layer('B_Countries', 'Countries', ['layer_tooltip' => 'y'])]);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        foreach ([$result->generic->datamodel->meta[0], $result->regions['b/b']->datamodel->meta[0]] as $layer) {
            $keys = array_keys(get_object_vars($layer));
            $this->assertSame('msp_config_generic_name', $keys[0]);
            $known = array_values(array_filter(
                $keys,
                static fn(string $key) => in_array($key, RegionConfigMerger::LAYER_KEY_ORDER, true)
            ));
            $positions = array_map(
                static fn(string $key) => array_search($key, RegionConfigMerger::LAYER_KEY_ORDER, true),
                $known
            );
            $sorted = $positions;
            sort($sorted);
            $this->assertSame($sorted, $positions, 'the keys follow RegionConfigMerger::LAYER_KEY_ORDER');
        }
    }

    public function testTheInfoPropertiesOfALayerThatOneConfigHasAreGenericToo(): void
    {
        $a = ConfigFactory::config([ConfigFactory::layer('A_Countries', 'Countries')]);
        $b = ConfigFactory::config([
            ConfigFactory::layer('B_Countries', 'Countries'),
            ConfigFactory::layer('B_Only', 'Only B', ['layer_info_properties' => [
                ['property_name' => 'id', 'enabled' => 1],
                ['property_name' => 'name', 'enabled' => 0],
            ]]),
        ]);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $only = $result->generic->datamodel->meta[1];
        $this->assertSame('OnlyB', $only->msp_config_generic_name);
        $this->assertSame(['id', 'name'], array_map(static fn($p) => $p->property_name, $only->layer_info_properties));
        $this->assertFalse(ConfigValues::has($result->regions['b/b']->datamodel->meta[1], 'layer_info_properties'));
        $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions['b/b'], $b));
    }

    public function testTheGenericConfigHoldsTheLayerNamesOfAllLayersEvenOfThoseOnlyOneConfigHas(): void
    {
        $a = self::configFor('A');
        $b = self::configFor('B');
        $b->datamodel->meta[] = ConfigFactory::layer('B_Only', 'Only B');

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $names = $result->generic->layer_names;
        $this->assertSame(['A_Countries', 'B_Countries'], $names->Countries);
        $this->assertSame(['B_Only'], $names->OnlyB, 'so the layer can join the generic config when another has it');
        $this->assertSame(
            ['metadata', 'datamodel', 'layer_names'],
            array_keys(get_object_vars($result->generic)),
            'next to the metadata and the datamodel, where merging does not look'
        );
    }

    public function testRestrictionsAreNeverGenericEveryRegionKeepsItsOwn(): void
    {
        $restriction = static fn(string $p, string $a, string $b) => ConfigFactory::restriction(
            $p . '_' . $a,
            $p . '_' . $b
        );
        $a = self::configFor('A', ['restrictions' => ConfigFactory::restrictions([
            $restriction('A', 'Countries', 'Ports'),
            $restriction('A', 'Ports', 'Wind'),
        ])]);
        $b = self::configFor('B', ['restrictions' => ConfigFactory::restrictions([
            $restriction('B', 'Countries', 'Ports'),
            $restriction('B', 'Ports', 'Wind'),
        ])]);
        $c = ConfigFactory::config( // no Wind layer
            [ConfigFactory::layer('C_Countries', 'Countries'), ConfigFactory::layer('C_Ports', 'Ports')],
            ['restrictions' => ConfigFactory::restrictions([$restriction('C', 'Countries', 'Ports')])]
        );
        $configs = ['a/a' => $a, 'b/b' => $b, 'c/c' => $c];

        [$result] = self::split($configs);

        $this->assertFalse(
            ConfigValues::has($result->generic->datamodel, 'restrictions'),
            'also not what all regions have'
        );
        $this->assertSame(
            ['Countries|Ports', 'Ports|WindFarms'],
            array_keys(get_object_vars($result->regions['a/a']->datamodel->restrictions))
        );
        $this->assertSame(
            ['Countries|Ports'],
            array_keys(get_object_vars($result->regions['c/c']->datamodel->restrictions))
        );
        foreach ($configs as $id => $original) {
            $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions[$id], $original), $id);
        }
    }

    public function testARestrictionThatRefersToALayerOfOneConfigOnlyIsNotGeneric(): void
    {
        $withOnly = static fn(string $p) => ConfigFactory::config(
            [
                ConfigFactory::layer($p . '_Countries', 'Countries'),
                ConfigFactory::layer($p . '_Only', 'Only ' . $p),
            ],
            ['restrictions' => ConfigFactory::restrictions([
                ConfigFactory::restriction($p . '_Countries', $p . '_Only'),
            ])]
        );
        $a = $withOnly('A');
        $b = $withOnly('B');

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $this->assertFalse(ConfigValues::has($result->generic->datamodel, 'restrictions'));
        $this->assertSame(
            ['Countries|OnlyA'],
            array_keys(get_object_vars($result->regions['a/a']->datamodel->restrictions))
        );
        $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions['a/a'], $a));
    }

    public function testListItemsOfSelAreGenericWhenEveryConfigThatHasTheLayerHasThem(): void
    {
        $a = self::configFor('A');
        $a->datamodel->SEL->shipping_lane_layers = ['A_Ports', 'A_Wind'];
        $a->datamodel->SEL->port_layers = ConfigFactory::objects([
            ['layer_name' => 'A_Ports', 'port_type' => 'DefinedPort'],
        ]);
        $b = self::configFor('B');
        $b->datamodel->SEL->shipping_lane_layers = ['B_Ports', 'B_Wind'];
        $b->datamodel->SEL->port_layers = ConfigFactory::objects([
            ['layer_name' => 'B_Ports', 'port_type' => 'DefinedPort'],
            ['layer_name' => 'B_Wind', 'port_type' => 'MaintenanceDestination'],
        ]);
        $c = ConfigFactory::config( // no Wind layer
            [ConfigFactory::layer('C_Countries', 'Countries'), ConfigFactory::layer('C_Ports', 'Ports')]
        );
        $c->datamodel->SEL->shipping_lane_layers = ['C_Ports'];
        $c->datamodel->SEL->port_layers = ConfigFactory::objects([
            ['layer_name' => 'C_Ports', 'port_type' => 'DefinedPort'],
        ]);
        $configs = ['a/a' => $a, 'b/b' => $b, 'c/c' => $c];

        [$result] = self::split($configs);

        $sel = $result->generic->datamodel->simulation_settings->SEL;
        $this->assertSame(
            ['Ports', 'WindFarms'],
            $sel->shipping_lane_layers,
            'WindFarms: the two configs that have the layer'
        );
        $this->assertSame(
            [['layer_name' => 'Ports', 'port_type' => 'DefinedPort']],
            array_map('get_object_vars', $sel->port_layers),
            'A has the WindFarms layer but not this port: it stays in the config that has it'
        );
        $regionB = $result->regions['b/b']->datamodel->simulation_settings->SEL;
        $this->assertSame(
            [['layer_name' => 'WindFarms', 'port_type' => 'MaintenanceDestination']],
            array_map('get_object_vars', $regionB->port_layers)
        );
        foreach ($configs as $id => $original) {
            $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions[$id], $original), $id);
        }
    }

    public function testLayerInfoPropertiesAreGenericByNameAndAConfigCanOverrideTheVersion(): void
    {
        $withProperties = static fn(string $p, array $properties) => ConfigFactory::config([
            ConfigFactory::layer($p . '_Countries', 'Countries', ['layer_info_properties' => $properties]),
            ConfigFactory::layer($p . '_Ports', 'Ports'),
        ]);
        $shared = [['property_name' => 'id', 'enabled' => 1], ['property_name' => 'name', 'enabled' => 1]];
        $a = $withProperties('A', $shared);
        $b = $withProperties('B', $shared);
        $c = $withProperties('C', [
            ['property_name' => 'only_c', 'enabled' => 1],
            ['property_name' => 'id', 'enabled' => 0],
            ['property_name' => 'name', 'enabled' => 1],
        ]);
        $configs = ['a/a' => $a, 'b/b' => $b, 'c/c' => $c];

        [$result] = self::split($configs);

        $generic = $result->generic->datamodel->meta[0]->layer_info_properties;
        $this->assertSame(['id', 'name'], array_map(static fn($p) => $p->property_name, $generic));
        $this->assertSame(1, $generic[0]->enabled, 'the version that A and B share');
        $this->assertFalse(ConfigValues::has($result->regions['a/a']->datamodel->meta[0], 'layer_info_properties'));
        $carried = $result->regions['c/c']->datamodel->meta[0]->layer_info_properties;
        $this->assertSame(
            [['property_name' => 'id', 'enabled' => 0], ['property_name' => 'only_c', 'enabled' => 1]],
            array_map('get_object_vars', $carried),
            'C carries its version of id (merged into the generic one by the name) and the property only it has'
        );
        foreach ($configs as $id => $original) {
            $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions[$id], $original), $id);
        }
    }

    public function testAPropertyThatNoTwoConfigsShareStaysInTheConfigs(): void
    {
        $withProperty = static fn(string $p, int $enabled) => ConfigFactory::config([
            ConfigFactory::layer($p . '_Countries', 'Countries', [
                'layer_info_properties' => [['property_name' => 'id', 'enabled' => $enabled]],
            ]),
        ]);
        $a = $withProperty('A', 1);
        $b = $withProperty('B', 0);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $this->assertFalse(ConfigValues::has($result->generic->datamodel->meta[0], 'layer_info_properties'));
        $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions['a/a'], $a));
        $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions['b/b'], $b));
    }

    public function testEverySimulationInSimulationSettingsIsSplit(): void
    {
        $make = static function (string $p, int $x, bool $partial) {
            $config = self::configFor($p);
            $settings = ['ExternalSim' => ['url' => 'https://sim', 'mode' => 1]];
            if ($partial) {
                $settings['Partial'] = ['value' => 1];
            }
            $config->datamodel->simulation_settings = ConfigFactory::objects($settings);
            $config->datamodel->REL = ConfigFactory::objects(['x' => $x, 'same' => true]); // old style
            return $config;
        };
        $configs = ['a/a' => $make('A', 1, true), 'b/b' => $make('B', 1, true), 'c/c' => $make('C', 2, false)];

        [$result] = self::split($configs);

        $settings = $result->generic->datamodel->simulation_settings;
        $this->assertSame(['url' => 'https://sim', 'mode' => 1], get_object_vars($settings->ExternalSim));
        $this->assertSame(['x' => 1, 'same' => true], get_object_vars($settings->REL), 'A and B share x');
        $this->assertFalse(ConfigValues::has($settings, 'Partial'), 'not every config has it: it stays in the regions');
        $this->assertSame(['x' => 2], get_object_vars($result->regions['c/c']->datamodel->simulation_settings->REL));
        $this->assertSame(
            ['value' => 1],
            get_object_vars($result->regions['a/a']->datamodel->simulation_settings->Partial)
        );
        foreach ($configs as $id => $original) {
            $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions[$id], $original), $id);
        }
    }

    public function testSplittingConfigsThatWereSplitAlreadyChangesNothing(): void
    {
        [$split] = self::realSplit();
        $merged = [];
        foreach ($split->regions as $id => $region) {
            $merged[$id] = self::merger()->merge($split->generic, $region);
        }
        $registry = GenericNameRegistry::fromMap(ConfigParents::nameMapOf($split->generic));
        $registry->register($merged);

        $again = new ConfigSplitter($registry)->split($merged);

        $this->assertSameJson($split->generic, $again->generic, 'the generic config is the same');
        foreach ($split->regions as $id => $region) {
            $this->assertSameJson($region, $again->regions[$id], "$id is the same");
        }
    }

    public function testALayerNamedLikeAGenericLayerIsNoProblemBecauseEveryLayerHasAGenericName(): void
    {
        $a = self::configFor('A');
        $b = self::configFor('B');
        $b->datamodel->meta[] = ConfigFactory::layer('Countries', 'Unique Thing'); // 'Countries' is also a generic name

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $names = self::layerNames($result->generic->datamodel->meta);
        $this->assertContains('Countries', $names);
        $this->assertContains('UniqueThing', $names);
        $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions['b/b'], $b));
    }

    public function testARegionConfigAlwaysDeclaresItselfEvenWhenItHasNothingOfItsOwnToSay(): void
    {
        $a = self::configFor('A', ['SEL' => null, 'MEL' => null]);
        $b = self::configFor('B', ['SEL' => null, 'MEL' => null]);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        foreach ($result->regions as $id => $region) {
            $this->assertTrue(RegionConfigMerger::isRegionFormat($region), $id);
            $this->assertSame([], get_object_vars($region->datamodel->simulation_settings), $id);
        }
    }

    public function testLayerTypesOfEveryConfigAreGenericAndTheRestIsCarriedByTheRegion(): void
    {
        $a = ConfigFactory::config([ConfigFactory::layer('A_Wind', 'Wind Farms')]);
        $b = ConfigFactory::config([ConfigFactory::layer('B_Wind', 'Wind Farms', [
            'layer_type' => ConfigFactory::json(<<<'JSON'
                {
                    "0": {"displayName": "default", "approval": "EEZ", "value": 0, "polygonColor": "#6CFF1C80"},
                    "1": {"displayName": "other", "approval": "EEZ", "value": 1, "polygonColor": "#FF0000FF"},
                    "2": {"displayName": "extra", "approval": "EEZ", "value": 2, "polygonColor": "#00FF00FF"}
                }
                JSON),
        ])]);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $generic = $result->generic->datamodel->meta[0]->layer_type;
        $this->assertSame(['0', '1'], array_map(
            'strval',
            array_keys(get_object_vars($generic))
        ), 'only types every config has');
        $this->assertSame('second', $generic->{'1'}->displayName);
        $patch = $result->regions['b/b']->datamodel->meta[0]->layer_type;
        $this->assertSame(['displayName' => 'other'], get_object_vars($patch->{'1'}));
        $this->assertSame('extra', $patch->{'2'}->displayName);
        $this->assertFalse(ConfigValues::has($result->regions['a/a']->datamodel->meta[0], 'layer_type'));
    }

    /**
     * A layer whose type "0" has the given name and colour.
     *
     * @param array<string, mixed> $extra more fields of the type
     */
    private static function layerWithType(string $layer, string $name, string $color, array $extra = []): \stdClass
    {
        $type = ['displayName' => $name, 'approval' => 'EEZ', 'value' => 3, 'polygonColor' => $color] + $extra;
        return ConfigFactory::layer($layer, 'Wind Farms', [
            'layer_type' => ConfigFactory::json('{"0": ' . json_encode($type, JSON_THROW_ON_ERROR) . '}'),
        ]);
    }

    public function testLayerTypeIsAWholeTypeOfOneConfigChosenByTheMostCommonName(): void
    {
        $configs = [];
        foreach (
            [
                'a' => ['Pink', '#E252BBFF'], 'b' => ['Pink', '#E252BBFF'], 'c' => ['Green', '#111111FF'],
                'd' => ['Green', '#222222FF'], 'e' => ['Green', '#222222FF'],
            ] as $id => [$name, $color]
        ) {
            $layer = self::layerWithType(strtoupper($id) . '_Wind', $name, $color);
            $configs["$id/$id"] = ConfigFactory::config([$layer]);
        }

        [$result] = self::split($configs);

        $type = $result->generic->datamodel->meta[0]->layer_type->{'0'};
        $this->assertSame('Green', $type->displayName, 'the name most configs give the type');
        $this->assertSame('#222222FF', $type->polygonColor, 'the colour of the most common whole type with that name');
        $patch = static function (string $id) use ($result) {
            $layer = $result->regions["$id/$id"]->datamodel->meta[0];
            return ConfigValues::has($layer, 'layer_type') ? $layer->layer_type->{'0'} : null;
        };
        $this->assertSame(
            ['displayName' => 'Pink', 'polygonColor' => '#E252BBFF'],
            get_object_vars($patch('a'))
        );
        $this->assertSame(['polygonColor' => '#111111FF'], get_object_vars($patch('c')));
        $this->assertNull($patch('d'));
        foreach ($configs as $id => $original) {
            $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions[$id], $original), $id);
        }
    }

    public function testLayerTypeTieOnTheNameGoesToTheFirstConfigAsAWholeType(): void
    {
        $a = ConfigFactory::config([self::layerWithType('A_Wind', 'Green', '#111111FF')]);
        $b = ConfigFactory::config([self::layerWithType('B_Wind', 'Pink', '#222222FF')]);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $type = $result->generic->datamodel->meta[0]->layer_type->{'0'};
        $this->assertSame(['Green', '#111111FF'], [$type->displayName, $type->polygonColor], 'not a mix of the two');
        $this->assertSame(
            ['displayName' => 'Pink', 'polygonColor' => '#222222FF'],
            get_object_vars($result->regions['b/b']->datamodel->meta[0]->layer_type->{'0'})
        );
    }

    public function testLayerTypeFieldsThatNotEveryConfigHasStayInTheRegion(): void
    {
        $a = ConfigFactory::config([self::layerWithType('A_Wind', 'Green', '#111111FF')]);
        $b = ConfigFactory::config([self::layerWithType('B_Wind', 'Green', '#111111FF', ['extra' => 7])]);
        $configs = ['a/a' => $a, 'b/b' => $b];

        [$result] = self::split($configs);

        $this->assertFalse(ConfigValues::has($result->generic->datamodel->meta[0]->layer_type->{'0'}, 'extra'));
        $this->assertSame(
            ['extra' => 7],
            get_object_vars($result->regions['b/b']->datamodel->meta[0]->layer_type->{'0'})
        );
        foreach ($configs as $id => $original) {
            $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions[$id], $original), $id);
        }
    }

    public function testFieldsRemovedByTheDesignDocumentAreDroppedAndCounted(): void
    {
        $a = ConfigFactory::config([
            ConfigFactory::layer(
                'A_One',
                'One',
                ['layer_information' => 'wiki://One', 'layer_raster_filter_mode' => 2]
            ),
            ConfigFactory::layer('A_Two', 'Two'),
        ]);
        $b = ConfigFactory::config([ConfigFactory::layer('B_One', 'One')]);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $this->assertSame(3, $result->dropped['layer_width / layer_height of layers that are not raster layers']);
        $this->assertSame(1, $result->dropped['layer_information with a non-empty value']);
        $this->assertSame(1, $result->dropped['layer_raster_filter_mode with a value other than 1']);
        $documents = array_merge([$result->generic], array_values($result->regions));
        foreach ($documents as $document) {
            foreach ($document->datamodel->meta as $layer) {
                foreach (['layer_width', 'layer_height', 'layer_raster_filter_mode', 'layer_information'] as $key) {
                    $this->assertFalse(
                        ConfigValues::has($layer, $key),
                        "$key must be removed from " . ($layer->layer_name ?? $layer->msp_config_generic_name)
                    );
                }
            }
        }
    }

    public function testRasterLayersKeepTheirWidthAndHeight(): void
    {
        // the server needs the layer_height of a raster layer to download it from GeoServer, and it differs per layer
        $raster = static fn(string $name, string $short, int $width, int $height) => ConfigFactory::layer(
            $name,
            $short,
            ['layer_geotype' => 'raster', 'layer_width' => $width, 'layer_height' => $height]
        );
        $a = ConfigFactory::config([
            $raster('A_Bathymetry', 'Bathymetry', 131, 113),
            ConfigFactory::layer('A_Countries', 'Countries'),
        ]);
        $b = ConfigFactory::config([
            $raster('B_Bathymetry', 'Bathymetry', 76, 44),
            ConfigFactory::layer('B_Countries', 'Countries'),
            $raster('B_Only', 'Only Raster', 1024, 2048),
        ]);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $generic = $result->generic->datamodel->meta;
        $this->assertSame(['Bathymetry', 'Countries', 'OnlyRaster'], self::layerNames($generic));
        $this->assertSame(131, $generic[0]->layer_width, 'a tie goes to the first config');
        $this->assertSame(113, $generic[0]->layer_height);
        $this->assertFalse(ConfigValues::has($generic[1], 'layer_width'), 'removed from a layer that is not a raster');
        $this->assertFalse(ConfigValues::has($generic[1], 'layer_height'));
        $regionB = $result->regions['b/b']->datamodel->meta;
        $this->assertSame(76, $regionB[0]->layer_width, 'the size of this config is an override');
        $this->assertSame(44, $regionB[0]->layer_height);
        $this->assertSame(1024, $generic[2]->layer_width, 'also in a raster layer that only one config has');
        $this->assertSame(2048, $generic[2]->layer_height);
        $this->assertFalse(ConfigValues::has($regionB[2], 'layer_width'), 'it is in the generic layer');
        $this->assertSame(
            2,
            $result->dropped['layer_width / layer_height of layers that are not raster layers']
        );
        $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions['a/a'], $a));
        $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions['b/b'], $b));
    }

    public function testRegionSpecificSectionsOnlyExistInTheRegionFile(): void
    {
        $specific = [
            'plans', 'policy_settings', 'objectives', 'expertise_definitions', 'edition_name', 'region', 'start', 'end'
        ];
        $a = self::configFor(
            'A',
            ['plans' => [['plan_id' => 1]], 'objectives' => [['country_id' => 3]], 'edition_name' => 'Edition A']
        );
        $b = self::configFor('B', ['plans' => [['plan_id' => 2]], 'objectives' => [], 'edition_name' => 'Edition B']);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        foreach ($specific as $key) {
            $this->assertFalse(ConfigValues::has($result->generic->datamodel, $key), "$key must not be generic");
        }
        foreach (['a/a' => $a, 'b/b' => $b] as $id => $original) {
            foreach ($specific as $key) {
                $this->assertSameJson(
                    $original->datamodel->{$key},
                    $result->regions[$id]->datamodel->{$key},
                    "$id $key"
                );
            }
            $this->assertSameJson($original->metadata, $result->regions[$id]->metadata);
        }
    }

    public function testCelSelAndMelLiveInSimulationSettings(): void
    {
        $a = self::configFor('A');
        $b = self::configFor('B');
        $b->datamodel->MEL->rows = 20;

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $generic = $result->generic->datamodel;
        $this->assertEqualsCanonicalizing(
            ['meta', 'dependencies', 'simulation_settings'],
            self::datamodelKeys($result->generic)
        );
        foreach (['CEL', 'SEL', 'MEL'] as $name) {
            $this->assertFalse(ConfigValues::has($generic, $name), "$name must not be top-level in the generic config");
            foreach ($result->regions as $id => $region) {
                $this->assertFalse(ConfigValues::has($region->datamodel, $name), "$name must not be top-level in $id");
            }
        }
        $settings = $generic->simulation_settings;
        $this->assertSame('Oilbarrel', $settings->CEL->grey_centerpoint_sprite);
        $this->assertSame('Countries', $settings->SEL->country_border_layer, 'layer references become generic names');
        $this->assertSame(10000, $settings->SEL->shipping_lane_point_merge_distance);
        $this->assertSame(
            ['ecologyCategories'],
            array_keys(get_object_vars($settings->MEL)),
            'MEL is region specific except the categories'
        );
        $this->assertFalse(ConfigValues::has($settings->MEL->ecologyCategories[0], 'valueDefinitions'));
        $this->assertSame(2, $result->dropped['MEL ecologyCategories[].valueDefinitions']);

        $regionA = $result->regions['a/a']->datamodel->simulation_settings;
        $this->assertFalse(ConfigValues::has($regionA, 'CEL'), 'identical to the generic CEL');
        $this->assertFalse(ConfigValues::has($regionA->SEL, 'country_border_layer'));
        $this->assertTrue(
            ConfigValues::has($regionA->SEL, 'port_intensity'),
            'port_intensity is always region specific'
        );
        $this->assertSame(['modelfile', 'rows'], array_keys(get_object_vars($regionA->MEL)));
        $this->assertSame(20, $result->regions['b/b']->datamodel->simulation_settings->MEL->rows);
    }

    public function testCelOverrideStaysInTheRegion(): void
    {
        $a = self::configFor('A');
        $b = self::configFor('B');
        $c = self::configFor('C');
        $c->datamodel->CEL->grey_centerpoint_sprite = 'oilbarrel';

        [$result] = self::split(['a/a' => $a, 'b/b' => $b, 'c/c' => $c]);

        $this->assertSame('Oilbarrel', $result->generic->datamodel->simulation_settings->CEL->grey_centerpoint_sprite);
        $this->assertSame(
            ['grey_centerpoint_sprite' => 'oilbarrel'],
            get_object_vars($result->regions['c/c']->datamodel->simulation_settings->CEL)
        );
    }

    public function testRegionWithoutSelOrMelGetsAnExplicitNullSoItDoesNotInheritThem(): void
    {
        $a = self::configFor('A');
        $b = self::configFor('B');
        $c = self::configFor('C', ['SEL' => null, 'MEL' => null]);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b, 'c/c' => $c]);

        $this->assertTrue(ConfigValues::has($result->generic->datamodel->simulation_settings, 'SEL'));
        $simulation = $result->regions['c/c']->datamodel->simulation_settings;
        $this->assertTrue(ConfigValues::has($simulation, 'SEL'));
        $this->assertNull($simulation->SEL);
        $this->assertTrue(ConfigValues::has($simulation, 'MEL'));
        $this->assertNull($simulation->MEL);
        $this->assertFalse(ConfigValues::has($simulation, 'CEL'));
    }

    public function testSectionsThatAreListedAreKeptInTheRegionsAndNeverGeneric(): void
    {
        $a = self::configFor('A');
        $b = self::configFor('B');
        $configs = ['a/a' => $a, 'b/b' => $b];
        $registry = new GenericNameRegistry();
        $registry->register($configs);

        $result = new ConfigSplitter($registry, ['dependencies', 'simulation_settings'])->split($configs);

        $this->assertFalse(ConfigValues::has($result->generic->datamodel, 'dependencies'), 'the same in both configs');
        $this->assertFalse(ConfigValues::has($result->generic->datamodel, 'simulation_settings'));
        foreach ($configs as $id => $original) {
            $region = $result->regions[$id]->datamodel;
            $this->assertSameJson($original->datamodel->dependencies, $region->dependencies, $id);
            $this->assertSameJson($original->datamodel->CEL, $region->simulation_settings->CEL, $id);
            $this->assertSame([], self::differencesToOriginal($result->generic, $result->regions[$id], $original), $id);
        }
    }

    public function testTheSectionsThatAreListedAreOnesTheSplitterKnows(): void
    {
        $this->assertSame(
            [],
            array_diff(ConfigSplitter::REGION_DATAMODEL_KEYS, ['restrictions', 'dependencies', 'simulation_settings'])
        );
    }

    public function testRestrictionMapKeysAreRebuiltFromTheEntries(): void
    {
        $restrictions = static function (string $prefix, bool $withSecond, bool $wrongKey): \stdClass {
            $map = new \stdClass();
            $first = ConfigFactory::restriction($prefix . '_Countries', $prefix . '_Ports');
            $map->{$wrongKey ? 'WRONG KEY' : $first->startlayer . '|' . $first->endlayer} = [$first];
            if ($withSecond) {
                $second = ConfigFactory::restriction($prefix . '_Countries', $prefix . '_Wind', 'Only some configs');
                $map->{$second->startlayer . '|' . $second->endlayer} = [$second];
            }
            return $map;
        };
        $a = self::configFor('A', ['restrictions' => $restrictions('A', true, true)]);
        $b = self::configFor('B', ['restrictions' => $restrictions('B', true, false)]);
        $c = self::configFor('C', ['restrictions' => $restrictions('C', false, false)]);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b, 'c/c' => $c]);

        $this->assertFalse(ConfigValues::has($result->generic->datamodel, 'restrictions'));
        foreach (['a/a', 'b/b'] as $id) {
            $this->assertSame(
                ['Countries|Ports', 'Countries|WindFarms'],
                array_keys(get_object_vars($result->regions[$id]->datamodel->restrictions)),
                'the key of every group is startlayer|endlayer'
            );
        }
        $this->assertSame(
            ['Countries|Ports'],
            array_keys(get_object_vars($result->regions['c/c']->datamodel->restrictions))
        );
        $this->assertSame(1, $result->dropped['restriction map keys rewritten (did not match startlayer|endlayer)']);
    }

    public function testDependenciesAreGenericButAConfigReplacesThemAsAWhole(): void
    {
        $other = [
            'dependencies' =>
                ['groups' => [['name' => 'Other', 'entries' => [['name' => 'X', 'id' => 9]]]], 'links' => []]
        ];
        $a = self::configFor('A');
        $b = self::configFor('B');
        $c = self::configFor('C', $other);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b, 'c/c' => $c]);

        $this->assertSameJson($a->datamodel->dependencies, $result->generic->datamodel->dependencies);
        $this->assertFalse(ConfigValues::has($result->regions['a/a']->datamodel, 'dependencies'));
        $this->assertFalse(ConfigValues::has($result->regions['b/b']->datamodel, 'dependencies'));
        $this->assertSameJson($c->datamodel->dependencies, $result->regions['c/c']->datamodel->dependencies);
    }

    public function testSelListsTranslateLayerNamesAndRegionsAddTheirOwnItems(): void
    {
        $port = static fn(string $layer) => ['layer_name' => $layer, 'port_type' => 'DefinedPort'];
        $a = self::configFor('A');
        $a->datamodel->SEL->shipping_lane_layers = ['A_Ports'];
        $a->datamodel->SEL->port_layers = [ConfigFactory::objects($port('A_Ports'))];
        $b = self::configFor('B');
        $b->datamodel->SEL->shipping_lane_layers = ['B_Ports', 'B_Countries'];
        $b->datamodel->SEL->port_layers = [
            ConfigFactory::objects($port('B_Ports')), ConfigFactory::objects($port('B_Wind'))
        ];

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $genericSel = $result->generic->datamodel->simulation_settings->SEL;
        $this->assertSame(['Ports'], $genericSel->shipping_lane_layers);
        $this->assertSame('Ports', $genericSel->port_layers[0]->layer_name);
        $regionB = $result->regions['b/b']->datamodel->simulation_settings->SEL;
        $this->assertSame(['Countries'], $regionB->shipping_lane_layers);
        $this->assertSame('WindFarms', $regionB->port_layers[0]->layer_name);
        $this->assertFalse(
            ConfigValues::has($result->regions['a/a']->datamodel->simulation_settings->SEL, 'shipping_lane_layers')
        );
    }

    public function testSelKeysThatTheDesignDocumentDoesNotMentionStayRegionSpecificWithAWarning(): void
    {
        $a = self::configFor('A');
        $b = self::configFor('B');
        $a->datamodel->SEL->configured_routes = [ConfigFactory::objects(['source_port_id' => 'X'])];
        $b->datamodel->SEL->configured_routes = [ConfigFactory::objects(['source_port_id' => 'X'])];

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $this->assertFalse(
            ConfigValues::has($result->generic->datamodel->simulation_settings->SEL, 'configured_routes')
        );
        $this->assertTrue(
            ConfigValues::has($result->regions['a/a']->datamodel->simulation_settings->SEL, 'configured_routes')
        );
        $this->assertContains(
            'SEL.configured_routes is not covered by the design document; kept region specific.',
            $result->warnings
        );
    }

    public function testUnresolvableLayerReferencesAreKeptAndReported(): void
    {
        $a = self::configFor('A', ['restrictions' => ConfigFactory::restrictions([
            ConfigFactory::restriction('A_Countries', 'A_Gone'),
        ])]);
        $b = self::configFor('B');

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $entry = $result->regions['a/a']->datamodel->restrictions->{'Countries|A_Gone'}[0];
        $this->assertSame('A_Gone', $entry->endlayer);
        $this->assertNotEmpty(array_filter($result->warnings, static fn($w) => str_contains($w, '"A_Gone"')));
    }

    public function testRegionDocumentsKeepTheOrderOfTheLayers(): void
    {
        $a = self::configFor('A');
        $b = self::configFor('B');
        $b->datamodel->meta = array_reverse($b->datamodel->meta);

        [$result] = self::split(['a/a' => $a, 'b/b' => $b]);

        $this->assertSame(
            ['B_Wind', 'B_Ports', 'B_Countries'],
            array_map(static fn($l) => $l->layer_name, $result->regions['b/b']->datamodel->meta)
        );
    }

    public function testInputsThatAlreadyUseSimulationSettingsGiveTheSameResult(): void
    {
        $a = self::configFor('A');
        $b = self::configFor('B');
        $b->datamodel->MEL->rows = 20;
        [$expected] = self::split(['a/a' => $a, 'b/b' => $b]);

        [$actual] = self::split([
            'a/a' => RegionConfigMerger::toSimulationSettings($a),
            'b/b' => RegionConfigMerger::toSimulationSettings($b),
        ]);

        $this->assertSameJson($expected->generic, $actual->generic);
        $this->assertSameJson($expected->regions, $actual->regions);
    }

    public function testInputsAreNotModified(): void
    {
        $a = self::configFor(
            'A',
            ['restrictions' => ConfigFactory::restrictions([ConfigFactory::restriction('A_Countries', 'A_Ports')])]
        );
        $b = self::configFor('B');
        $before = self::canonical([$a, $b]);

        self::split(['a/a' => $a, 'b/b' => $b]);

        $this->assertSameContents($before, self::canonical([$a, $b]));
    }

    public function testSplittingIsDeterministic(): void
    {
        $a = self::configFor('A');
        $b = self::configFor('B');
        $b->datamodel->SEL->output_configuration->pixels_per_mel_cell = 20;

        [$first] = self::split(['a/a' => $a, 'b/b' => $b]);
        [$second] = self::split(['a/a' => $a, 'b/b' => $b]);

        $this->assertSame(
            json_encode($first->generic, ConfigValues::ENCODE_FLAGS),
            json_encode($second->generic, ConfigValues::ENCODE_FLAGS)
        );
        $this->assertSame(
            json_encode($first->regions, ConfigValues::ENCODE_FLAGS),
            json_encode($second->regions, ConfigValues::ENCODE_FLAGS)
        );
    }

    /**
     * @throws \JsonException
     */
    public function testRealConfigsSplitLosslessly(): void
    {
        [$result] = self::realSplit();

        foreach (self::realConfigs() as $id => $original) {
            $this->assertSame(
                [],
                self::differencesToOriginal($result->generic, $result->regions[$id], $original),
                "Merging the region file of $id with the generic config must give back the original"
            );
        }
    }

    /**
     * @throws \JsonException
     */
    public function testRealRegionFilesListEveryLayerInTheOriginalOrder(): void
    {
        [$result] = self::realSplit();
        $generic = self::layerNames($result->generic->datamodel->meta);

        foreach (self::realConfigs() as $id => $original) {
            $region = $result->regions[$id]->datamodel->meta;
            $this->assertSame(
                array_map(static fn($l) => $l->layer_name, $original->datamodel->meta),
                array_map(static fn($l) => $l->layer_name, $region),
                $id
            );
            foreach ($region as $entry) {
                if (isset($entry->msp_config_generic_name)) {
                    $this->assertContains($entry->msp_config_generic_name, $generic);
                }
            }
        }
    }

    /**
     * @throws \JsonException
     */
    public function testRealRegionFilesAreSmallerThanTheOriginals(): void
    {
        [$result] = self::realSplit();

        foreach (self::realConfigs() as $id => $original) {
            $this->assertLessThan(self::byteSize($original), self::byteSize($result->regions[$id]), $id);
        }
    }
}
