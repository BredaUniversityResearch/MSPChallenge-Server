<?php

namespace App\Tests\ServerManager\Config;

use MspChallenge\ConfigTools\ConfigDirectory;
use MspChallenge\ConfigTools\ConfigParents;
use MspChallenge\ConfigTools\Merge\ConfigComparator;
use MspChallenge\ConfigTools\Merge\ConfigFileStripper;
use MspChallenge\ConfigTools\Merge\ConfigNormalizer;
use MspChallenge\ConfigTools\Merge\RegionConfigMerger;
use MspChallenge\ConfigTools\Merge\StripPlan;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The configs that are shipped in ServerManager/configfiles, in whatever state they are (complete, or stripped):
 * merged with their parents they must still give the original configs (git revision d6e5d75, before they were
 * stripped). This keeps the generic configs and the stripped configs consistent with each other in this repository.
 * The config tools themselves are tested in the package msp-challenge/config-tools.
 *
 * The originals are read from git history: the tests are skipped when git or that revision is not there (a shallow
 * clone).
 */
class ShippedConfigsTest extends TestCase
{
    private const string ORIGINALS_REVISION = 'd6e5d75195ac4bf25d10ef7cb4342659fa2d22a8';
    private const string PATH_IN_REPOSITORY = 'ServerManager/configfiles';

    private static function projectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function configDir(): string
    {
        return self::projectDir() . '/' . self::PATH_IN_REPOSITORY;
    }

    /**
     * The original of a config, or null when git cannot give it.
     */
    private static function original(string $id): ?\stdClass
    {
        $process = new Process(
            ['git', 'show', self::ORIGINALS_REVISION . ':' . self::PATH_IN_REPOSITORY . '/' . $id . '.json'],
            self::projectDir()
        );
        $process->run();
        if (!$process->isSuccessful()) {
            return null;
        }
        $config = json_decode($process->getOutput(), false, 512, JSON_THROW_ON_ERROR);
        return $config instanceof \stdClass ? $config : null;
    }

    /**
     * @return array<string, array{path: string, original: \stdClass}> config id => the shipped config that has an
     *         original in git
     */
    private static function shipped(): array
    {
        $shipped = [];
        foreach (new ConfigDirectory(self::configDir())->configFiles() as $id => $path) {
            $original = self::original($id);
            if ($original !== null) {
                $shipped[$id] = ['path' => $path, 'original' => $original];
            }
        }
        if ($shipped === []) {
            self::markTestSkipped(
                'No original of the shipped configs: git, or revision ' . substr(self::ORIGINALS_REVISION, 0, 7)
                . ' is not available here (a shallow clone?)'
            );
        }
        return $shipped;
    }

    private static function parents(): ConfigParents
    {
        return ConfigParents::fromDirectory(new ConfigDirectory(self::configDir()));
    }

    public function testEveryShippedConfigStillGivesItsOriginalWhenMergedWithItsParents(): void
    {
        $directory = new ConfigDirectory(self::configDir());
        $normalizer = new ConfigNormalizer();

        foreach (self::shipped() as $id => $shipped) {
            $config = $directory->read($shipped['path']);
            $this->assertSame(
                [],
                new ConfigComparator()->differences(
                    $normalizer->normalize($shipped['original']),
                    $normalizer->normalize(
                        new RegionConfigMerger()->merge(self::parents()->poolOf($config, $id), $config)
                    )
                ),
                "$id no longer gives its original config: run app:config:verify to see why"
            );
        }
    }

    public function testStrippedShippedConfigsCannotBeStrippedFurther(): void
    {
        $directory = new ConfigDirectory(self::configDir());
        $parents = self::parents();
        $stripper = new ConfigFileStripper();

        $checked = 0;
        foreach (self::shipped() as $id => $shipped) {
            $config = $directory->read($shipped['path']);
            $parent = ConfigParents::parentOf($config);
            if ($parent === null) {
                continue;
            }
            $plan = $stripper->plan(
                $id,
                $shipped['path'],
                $config,
                $parents->poolOfParent($parent, $id),
                $parents->namesOfParent($parent, $id),
                new RegionConfigMerger()->merge($parents->poolOf($config, $id), $config),
                $parent
            );
            $this->assertSame(
                StripPlan::UNCHANGED,
                $plan->status,
                "$id can be stripped further (or not at all): run app:config:strip --apply"
            );
            $checked++;
        }
        if ($checked === 0) {
            $this->markTestSkipped('The shipped configs are not stripped yet.');
        }
    }

    public function testTheGenericConfigsOfTheShippedConfigsKnowTheirLayerNames(): void
    {
        $directory = new ConfigDirectory(self::configDir());
        $parents = self::parents();

        $checked = 0;
        foreach (self::shipped() as $id => $shipped) {
            $parent = ConfigParents::parentOf($directory->read($shipped['path']));
            if ($parent === null) {
                continue;
            }
            $map = $parents->nameMapOfParent($parent, $id);
            $names = $parents->namesOfParent($parent, $id);
            // every layer has a generic name, also the ones that only one config uses: they are not in the generic
            // config (it holds the layers 2 or more configs use), but their name is kept so they can join it later
            foreach ($shipped['original']->datamodel->meta as $layer) {
                $this->assertNotNull($names->get($layer->layer_name), "$id: no generic name for $layer->layer_name");
            }
            // and every layer of the generic configs is in the layer names, with the layer names that use it
            foreach ($parents->poolOfParent($parent, $id)->datamodel->meta as $layer) {
                $this->assertNotEmpty($map[$layer->msp_config_generic_name] ?? [], $layer->msp_config_generic_name);
            }
            $checked++;
        }
        if ($checked === 0) {
            $this->markTestSkipped('The shipped configs are not stripped yet.');
        }
    }
}
