<?php

/**
 * This file is part of O3-Shop.
 *
 * O3-Shop is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3.
 *
 * O3-Shop is distributed in the hope that it will be useful, but
 * WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU
 * General Public License for more details.
 * You should have received a copy of the GNU General Public License
 * along with O3-Shop.  If not, see <http://www.gnu.org/licenses/>
 *
 * @copyright  Copyright (c) 2026 O3-Shop (https://www.o3-shop.com)
 * @license    https://www.gnu.org/licenses/gpl-3.0  GNU General Public License 3 (GPLv3)
 */

declare(strict_types=1);

namespace OxidSolutionCatalysts\PayPal\Tests\Unit\Core\Upgrade;

use Doctrine\DBAL\Query\QueryBuilder;
use OxidEsales\EshopCommunity\Internal\Framework\Database\QueryBuilderFactoryInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Dao\ModuleConfigurationDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Dao\ShopConfigurationDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Dao\ShopEnvironmentConfigurationDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\DataObject\ModuleConfiguration;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\DataObject\ModuleConfiguration\ClassExtension;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\DataObject\ShopConfiguration;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Setting\Setting;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Setting\SettingDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Setup\Bridge\ModuleActivationBridgeInterface;
use OxidSolutionCatalysts\PayPal\Core\Upgrade\ModuleIdUpgrade;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

final class ModuleIdUpgradeTest extends TestCase
{
    private const VIEW_CONFIG = 'OxidEsales\Eshop\Core\ViewConfig';
    private const PAYPAL_VIEW_CONFIG = 'OxidSolutionCatalysts\PayPal\Core\ViewConfig';
    private const OTHER_VIEW_CONFIG = 'Other\Module\ViewConfig';
    private const ORDER = 'OxidEsales\Eshop\Application\Model\Order';
    private const PAYPAL_ORDER = 'OxidSolutionCatalysts\PayPal\Model\Order';
    private const LEGACY_ONLY = 'OxidSolutionCatalysts\PayPal\Model\Removed';

    /** @var array<int, ShopConfiguration> */
    private array $shops = [];
    /** @var array<int, array<string, bool>> active module ids per shop */
    private array $active = [];
    /** @var list<string> */
    private array $activationLog = [];
    /** @var list<array{string, mixed, string, int}> */
    private array $settingDaoSaves = [];
    /** @var list<array{string, string, int}> */
    private array $executedDeletes = [];
    /** @var list<string> */
    private array $messages = [];
    private ?string $failActivationOf = null;
    private int $failShopConfigurationSaves = 0;
    private int $failDeletes = 0;
    private bool $wasRunningDuringActivation = false;
    /** @var array<int, array<string, mixed>> */
    private array $environment = [];
    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/o3-paypal-module-id-' . bin2hex(random_bytes(4));
        mkdir($this->workDir . '/modules/osc/paypal', 0777, true);
        file_put_contents($this->workDir . '/modules/osc/paypal/metadata.php', '<?php');
        mkdir($this->workDir . '/tmp/osc_paypal', 0777, true);
        file_put_contents($this->workDir . '/tmp/osc_paypal/token.json', '{}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->workDir);
        parent::tearDown();
    }

    public function testActiveLegacyModuleIsMovedWithItsSettingsAndStaysActive(): void
    {
        $this->givenShop(1, true, ['oscPayPalSandboxMode' => true, 'oscPayPalSandboxClientId' => 'client-1']);

        $this->upgrade()->run();

        $this->assertFalse($this->shops[1]->hasModuleConfiguration('osc_paypal'));
        $this->assertTrue($this->isActive(1, 'o3_paypal'));
        $this->assertFalse($this->isActive(1, 'osc_paypal'));
        $this->assertSame(['activate o3_paypal 1', 'deactivate osc_paypal 1'], $this->activationLog);
        $this->assertSame(true, $this->settingValue(1, 'oscPayPalSandboxMode'));
        $this->assertSame('client-1', $this->settingValue(1, 'oscPayPalSandboxClientId'));
        $this->assertSame(
            [['oxconfig', 'module:osc_paypal', 1], ['oxtplblocks', 'osc_paypal', 1]],
            $this->executedDeletes
        );
    }

    public function testSettingsFromTheEnvironmentFileAreCopiedWithAWarning(): void
    {
        $this->givenShop(1, true, ['oscPayPalSandboxClientId' => 'client-env']);
        $this->environment[1] = ['modules' => ['osc_paypal' => ['moduleSettings' => [
            'oscPayPalSandboxClientId' => ['value' => 'client-env'],
            'notAPayPalSetting' => ['value' => 'ignored'],
        ]]]];

        $this->upgrade()->run();

        $this->assertSame('client-env', $this->settingValue(1, 'oscPayPalSandboxClientId'));
        $this->assertStringContainsString(
            "[warning] Shop-ID '1': settings 'oscPayPalSandboxClientId' of module 'osc_paypal' come from "
            . "'var/configuration/environment/1.yaml'",
            implode("\n", $this->messages)
        );
        $this->assertStringNotContainsString('notAPayPalSetting', implode("\n", $this->messages));
    }

    public function testNoEnvironmentWarningWithoutOverrides(): void
    {
        $this->givenShop(1, true, ['oscPayPalSandboxClientId' => 'client-1']);
        $this->environment[1] = ['modules' => ['o3_paypal' => ['moduleSettings' => ['x' => ['value' => 1]]]]];

        $this->upgrade()->run();

        $this->assertStringNotContainsString('[warning]', implode("\n", $this->messages));
    }

    public function testInactiveLegacyModuleIsMovedWithItsSettingsAndStaysInactive(): void
    {
        $this->givenShop(1, false, ['oscPayPalSandboxClientId' => 'client-2']);

        $this->upgrade()->run();

        $this->assertFalse($this->shops[1]->hasModuleConfiguration('osc_paypal'));
        $this->assertSame([], $this->activationLog);
        $this->assertFalse($this->isActive(1, 'o3_paypal'));
        $this->assertSame('client-2', $this->settingValue(1, 'oscPayPalSandboxClientId'));
        $this->assertSame([], $this->settingDaoSaves, 'an inactive module has no oxconfig settings to update');
    }

    public function testRunThatStoppedAfterActivatingTheNewModuleIsFinishedWithSettingsInOxconfig(): void
    {
        $this->givenShop(1, true, ['oscPayPalSandboxClientId' => 'client-3']);
        $this->active[1]['o3_paypal'] = true;

        $this->upgrade()->run();

        $this->assertSame(['deactivate osc_paypal 1'], $this->activationLog);
        $this->assertTrue($this->isActive(1, 'o3_paypal'));
        $this->assertSame([['oscPayPalSandboxClientId', 'client-3', 'o3_paypal', 1]], $this->settingDaoSaves);
        $this->assertFalse($this->shops[1]->hasModuleConfiguration('osc_paypal'));
    }

    public function testRunThatStoppedAfterDeactivatingTheLegacyModuleKeepsTheNewOneActive(): void
    {
        $this->givenShop(1, false, ['oscPayPalSandboxClientId' => 'client-4']);
        $this->active[1]['o3_paypal'] = true;

        $this->upgrade()->run();

        $this->assertSame([], $this->activationLog);
        $this->assertTrue($this->isActive(1, 'o3_paypal'));
        $this->assertFalse($this->shops[1]->hasModuleConfiguration('osc_paypal'));
    }

    public function testEveryShopIsMovedWithItsOwnStateAndSettings(): void
    {
        $this->givenShop(1, true, ['oscPayPalSandboxClientId' => 'client-shop-1']);
        $this->givenShop(2, false, ['oscPayPalSandboxClientId' => 'client-shop-2']);
        $this->active[2]['o3_paypal'] = true;

        $this->upgrade()->run();

        $this->assertSame(
            ['activate o3_paypal 1', 'deactivate osc_paypal 1'],
            $this->activationLog
        );
        $this->assertSame('client-shop-1', $this->settingValue(1, 'oscPayPalSandboxClientId'));
        $this->assertSame('client-shop-2', $this->settingValue(2, 'oscPayPalSandboxClientId'));
        $this->assertSame([['oscPayPalSandboxClientId', 'client-shop-2', 'o3_paypal', 2]], $this->settingDaoSaves);
        $this->assertContains(['oxconfig', 'module:osc_paypal', 2], $this->executedDeletes);
        $this->assertFalse($this->shops[2]->hasModuleConfiguration('osc_paypal'));
    }

    public function testNewModulesClassExtensionsStayInTheChainInTheirPlace(): void
    {
        $this->givenShop(1, true, []);
        $this->shops[1]->getModuleConfiguration('osc_paypal')
            ->addClassExtension(new ClassExtension(self::ORDER, self::LEGACY_ONLY));
        $this->shops[1]->getClassExtensionsChain()->setChain([
            self::VIEW_CONFIG => [self::PAYPAL_VIEW_CONFIG, self::OTHER_VIEW_CONFIG],
            self::ORDER => [self::PAYPAL_ORDER, self::LEGACY_ONLY],
        ]);

        $this->upgrade()->run();

        $this->assertSame(
            [
                self::VIEW_CONFIG => [self::PAYPAL_VIEW_CONFIG, self::OTHER_VIEW_CONFIG],
                self::ORDER => [self::PAYPAL_ORDER],
            ],
            $this->shops[1]->getClassExtensionsChain()->getChain()
        );
    }

    public function testLegacyExtensionMissingFromTheChainDoesNotStopTheMove(): void
    {
        $this->givenShop(1, false, []);
        $this->shops[1]->getClassExtensionsChain()->setChain([self::VIEW_CONFIG => [self::OTHER_VIEW_CONFIG]]);

        $this->upgrade()->run();

        $this->assertFalse($this->shops[1]->hasModuleConfiguration('osc_paypal'));
        $this->assertSame(
            [
                self::VIEW_CONFIG => [self::OTHER_VIEW_CONFIG, self::PAYPAL_VIEW_CONFIG],
                self::ORDER => [self::PAYPAL_ORDER],
            ],
            $this->shops[1]->getClassExtensionsChain()->getChain()
        );
    }

    public function testShopWithoutLegacyModuleIsLeftAlone(): void
    {
        $shop = new ShopConfiguration();
        $shop->addModuleConfiguration($this->moduleConfiguration('o3_paypal', 'o3-shop/paypal', ['oscPayPalSandboxClientId' => '']));
        $this->shops[1] = $shop;

        $this->upgrade()->run();

        $this->assertSame([], $this->activationLog);
        $this->assertSame([], $this->executedDeletes);
        $this->assertSame('', $this->settingValue(1, 'oscPayPalSandboxClientId'));
    }

    public function testMissingNewModuleConfigurationStopsBeforeAnythingChanges(): void
    {
        $shop = new ShopConfiguration();
        $shop->addModuleConfiguration($this->moduleConfiguration('osc_paypal', 'osc/paypal', ['oscPayPalSandboxClientId' => 'x']));
        $this->shops[1] = $shop;
        $this->active[1]['osc_paypal'] = true;

        try {
            $this->upgrade()->run();
            $this->fail('expected the move to stop');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString("has no configuration of module 'o3_paypal'", $exception->getMessage());
        }

        $this->assertSame([], $this->activationLog);
        $this->assertTrue($this->isActive(1, 'osc_paypal'));
        $this->assertDirectoryExists($this->workDir . '/modules/osc/paypal');
    }

    public function testFailedActivationLeavesTheLegacyModuleActiveAndInPlace(): void
    {
        $this->givenShop(1, true, ['oscPayPalSandboxClientId' => 'client-5']);
        $this->failActivationOf = 'o3_paypal';

        try {
            $this->upgrade()->run();
            $this->fail('expected the activation failure to propagate');
        } catch (RuntimeException $exception) {
            $this->assertSame('activation failed', $exception->getMessage());
        }

        $this->assertSame([], $this->activationLog, 'osc_paypal must not be deactivated');
        $this->assertTrue($this->isActive(1, 'osc_paypal'));
        $this->assertTrue($this->shops[1]->hasModuleConfiguration('osc_paypal'));
        $this->assertDirectoryExists($this->workDir . '/modules/osc/paypal');
        $this->assertFalse(ModuleIdUpgrade::isRunning());
    }

    public function testOldModuleAndCacheDirectoriesAreRemoved(): void
    {
        $this->givenShop(1, false, []);

        $this->upgrade()->run();

        $this->assertDirectoryDoesNotExist($this->workDir . '/modules/osc/paypal');
        $this->assertDirectoryDoesNotExist($this->workDir . '/modules/osc', 'an empty vendor directory goes too');
        $this->assertDirectoryDoesNotExist($this->workDir . '/tmp/osc_paypal');
    }

    public function testVendorDirectoryWithOtherModulesIsKept(): void
    {
        mkdir($this->workDir . '/modules/osc/other', 0777, true);
        $this->givenShop(1, false, []);

        $this->upgrade()->run();

        $this->assertDirectoryDoesNotExist($this->workDir . '/modules/osc/paypal');
        $this->assertDirectoryExists($this->workDir . '/modules/osc/other');
    }

    public function testGitCheckoutInTheOldDirectoryIsKept(): void
    {
        mkdir($this->workDir . '/modules/osc/paypal/.git');
        $this->givenShop(1, false, []);

        $this->upgrade()->run();

        $this->assertFileExists($this->workDir . '/modules/osc/paypal/metadata.php');
        $this->assertStringContainsString('[warning] Kept', implode("\n", $this->messages));
        $this->assertStringContainsString('it is a git checkout', implode("\n", $this->messages));
    }

    public function testSymlinkedOldDirectoryIsUnlinkedWithoutTouchingItsTarget(): void
    {
        (new Filesystem())->remove($this->workDir . '/modules/osc/paypal');
        mkdir($this->workDir . '/checkout', 0777, true);
        file_put_contents($this->workDir . '/checkout/metadata.php', '<?php');
        symlink($this->workDir . '/checkout', $this->workDir . '/modules/osc/paypal');
        $this->givenShop(1, false, []);

        $this->upgrade()->run();

        $this->assertFalse(is_link($this->workDir . '/modules/osc/paypal'));
        $this->assertFileExists($this->workDir . '/checkout/metadata.php');
    }

    public function testDirectoryThatCannotBeRemovedIsReportedWithoutFailingTheMove(): void
    {
        $this->givenShop(1, true, ['oscPayPalSandboxClientId' => 'client-6']);
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('exists')->willReturnCallback(static fn (string $path): bool => file_exists($path));
        $filesystem->method('remove')->willThrowException(new IOException('Permission denied'));

        $this->upgrade($filesystem)->run();

        $this->assertFalse($this->shops[1]->hasModuleConfiguration('osc_paypal'));
        $this->assertTrue($this->isActive(1, 'o3_paypal'));
        $this->assertStringContainsString("remove it by hand: 'Permission denied'.", implode("\n", $this->messages));
        $this->assertStringContainsString('[warning] Could not remove', implode("\n", $this->messages));
    }

    public function testActivatedNewModuleIsStoredAsConfigured(): void
    {
        $this->givenShop(1, true, []);

        $this->upgrade()->run();

        $this->assertTrue(
            $this->shops[1]->getModuleConfiguration('o3_paypal')->isConfigured(),
            'a stale configuration saved over the activation would deactivate o3_paypal on the next apply-configuration'
        );
    }

    public function testRunThatStoppedBeforeSavingTheConfigurationIsFinishedByTheNextRun(): void
    {
        $this->givenShop(1, true, ['oscPayPalSandboxClientId' => 'client-7']);
        $this->failShopConfigurationSaves = 1;

        try {
            $this->upgrade()->run();
            $this->fail('expected the save failure to propagate');
        } catch (RuntimeException $exception) {
            $this->assertSame('disk full', $exception->getMessage());
        }
        $this->assertTrue($this->shops[1]->hasModuleConfiguration('osc_paypal'));
        $this->assertDirectoryExists($this->workDir . '/modules/osc/paypal');

        $this->upgrade()->run();

        $this->assertFalse($this->shops[1]->hasModuleConfiguration('osc_paypal'));
        $this->assertTrue($this->isActive(1, 'o3_paypal'));
        $this->assertSame('client-7', $this->settingValue(1, 'oscPayPalSandboxClientId'));
        $this->assertDirectoryDoesNotExist($this->workDir . '/modules/osc/paypal');
    }

    public function testRunThatStoppedWhileDeletingRowsIsFinishedByTheNextRun(): void
    {
        $this->givenShop(1, true, []);
        $this->failDeletes = 1;

        try {
            $this->upgrade()->run();
            $this->fail('expected the delete failure to propagate');
        } catch (RuntimeException $exception) {
            $this->assertSame('lost connection', $exception->getMessage());
        }
        $this->assertTrue(
            $this->shops[1]->hasModuleConfiguration('osc_paypal'),
            'the configuration must outlive the rows, or a rerun would skip the shop'
        );

        $this->upgrade()->run();

        $this->assertSame(
            [['oxconfig', 'module:osc_paypal', 1], ['oxtplblocks', 'osc_paypal', 1]],
            $this->executedDeletes
        );
        $this->assertFalse($this->shops[1]->hasModuleConfiguration('osc_paypal'));
    }

    public function testLeftoverDirectoryWithoutConfigurationIsRemoved(): void
    {
        $shop = new ShopConfiguration();
        $shop->addModuleConfiguration($this->moduleConfiguration('o3_paypal', 'o3-shop/paypal', []));
        $this->shops[1] = $shop;

        $this->upgrade()->run();

        $this->assertDirectoryDoesNotExist($this->workDir . '/modules/osc/paypal');
    }

    public function testOldDirectoryBehindASymlinkedVendorDirectoryIsKept(): void
    {
        (new Filesystem())->rename($this->workDir . '/modules/osc', $this->workDir . '/elsewhere');
        symlink($this->workDir . '/elsewhere', $this->workDir . '/modules/osc');
        $this->givenShop(1, false, []);

        $this->upgrade()->run();

        $this->assertFileExists($this->workDir . '/elsewhere/paypal/metadata.php');
        $this->assertStringContainsString('is a symlink', implode("\n", $this->messages));
        $this->assertStringContainsString('[warning] Kept', implode("\n", $this->messages));
    }

    public function testActivationRunsWhileTheMoveReportsRunning(): void
    {
        $this->givenShop(1, true, []);

        $this->upgrade()->run();

        $this->assertTrue($this->wasRunningDuringActivation, 'onActivate must see the move running');
        $this->assertFalse(ModuleIdUpgrade::isRunning());
    }

    /**
     * @param array<string, mixed> $legacySettings
     */
    private function givenShop(int $shopId, bool $legacyActive, array $legacySettings): void
    {
        $defaults = array_fill_keys(array_keys($legacySettings), '');
        $shop = new ShopConfiguration();
        $shop->addModuleConfiguration($this->moduleConfiguration('osc_paypal', 'osc/paypal', $legacySettings));
        $shop->addModuleConfiguration($this->moduleConfiguration('o3_paypal', 'o3-shop/paypal', $defaults));
        $shop->getClassExtensionsChain()->setChain([
            self::VIEW_CONFIG => [self::PAYPAL_VIEW_CONFIG],
            self::ORDER => [self::PAYPAL_ORDER],
        ]);
        $this->shops[$shopId] = $shop;
        $this->active[$shopId]['osc_paypal'] = $legacyActive;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function moduleConfiguration(string $id, string $path, array $settings): ModuleConfiguration
    {
        $configuration = (new ModuleConfiguration())->setId($id)->setPath($path);
        $configuration->addClassExtension(new ClassExtension(self::VIEW_CONFIG, self::PAYPAL_VIEW_CONFIG));
        $configuration->addClassExtension(new ClassExtension(self::ORDER, self::PAYPAL_ORDER));
        foreach ($settings as $name => $value) {
            $configuration->addModuleSetting((new Setting())->setName($name)->setType('str')->setValue($value));
        }

        return $configuration;
    }

    private function isActive(int $shopId, string $moduleId): bool
    {
        return $this->active[$shopId][$moduleId] ?? false;
    }

    /**
     * @return mixed
     */
    private function settingValue(int $shopId, string $name)
    {
        return $this->shops[$shopId]->getModuleConfiguration('o3_paypal')->getModuleSetting($name)->getValue();
    }

    private function upgrade(?Filesystem $filesystem = null): ModuleIdUpgrade
    {
        // The DAOs hand out copies and store what is saved, like the yaml files behind them:
        // a change that is never saved, or saved from a stale object, shows in $this->shops.
        $shopConfigurationDao = $this->createMock(ShopConfigurationDaoInterface::class);
        $shopConfigurationDao->method('getAll')->willReturnCallback(
            fn (): array => array_map(static fn (ShopConfiguration $shop) => self::copy($shop), $this->shops)
        );
        $shopConfigurationDao->method('get')->willReturnCallback(
            fn (int $shopId): ShopConfiguration => self::copy($this->shops[$shopId])
        );
        $shopConfigurationDao->method('save')->willReturnCallback(
            function (ShopConfiguration $configuration, int $shopId): void {
                if ($this->failShopConfigurationSaves > 0) {
                    $this->failShopConfigurationSaves--;
                    throw new RuntimeException('disk full');
                }
                $this->shops[$shopId] = self::copy($configuration);
            }
        );

        $moduleConfigurationDao = $this->createMock(ModuleConfigurationDaoInterface::class);
        $moduleConfigurationDao->method('get')->willReturnCallback(
            fn (string $moduleId, int $shopId): ModuleConfiguration
                => self::copy($this->shops[$shopId]->getModuleConfiguration($moduleId))
        );
        $moduleConfigurationDao->method('save')->willReturnCallback(
            function (ModuleConfiguration $configuration, int $shopId): void {
                $this->shops[$shopId]->addModuleConfiguration(self::copy($configuration));
            }
        );

        $environmentDao = $this->createMock(ShopEnvironmentConfigurationDaoInterface::class);
        $environmentDao->method('get')->willReturnCallback(
            fn (int $shopId): array => $this->environment[$shopId] ?? []
        );

        $activationBridge = $this->createMock(ModuleActivationBridgeInterface::class);
        $activationBridge->method('isActive')->willReturnCallback(
            fn (string $moduleId, int $shopId): bool => $this->isActive($shopId, $moduleId)
        );
        $activationBridge->method('deactivate')->willReturnCallback(function (string $moduleId, int $shopId): void {
            $this->activationLog[] = 'deactivate ' . $moduleId . ' ' . $shopId;
            $this->active[$shopId][$moduleId] = false;
        });
        $activationBridge->method('activate')->willReturnCallback(function (string $moduleId, int $shopId): void {
            $this->wasRunningDuringActivation = ModuleIdUpgrade::isRunning();
            if ($moduleId === $this->failActivationOf) {
                throw new RuntimeException('activation failed');
            }
            $this->activationLog[] = 'activate ' . $moduleId . ' ' . $shopId;
            $this->active[$shopId][$moduleId] = true;
            // Like the core: activation saves the module configuration as configured.
            $this->shops[$shopId]->getModuleConfiguration($moduleId)->setConfigured(true);
        });

        $settingDao = $this->createMock(SettingDaoInterface::class);
        $settingDao->method('save')->willReturnCallback(function (Setting $setting, string $moduleId, int $shopId): void {
            $this->settingDaoSaves[] = [$setting->getName(), $setting->getValue(), $moduleId, $shopId];
        });

        return new ModuleIdUpgrade(
            $shopConfigurationDao,
            $moduleConfigurationDao,
            $environmentDao,
            $activationBridge,
            $settingDao,
            $this->queryBuilderFactory(),
            $filesystem ?? new Filesystem(),
            $this->workDir . '/modules',
            $this->workDir . '/tmp',
            function (string $message, string $level): void {
                $this->messages[] = '[' . $level . '] ' . $message;
            }
        );
    }

    /**
     * @template T of object
     * @param T $object
     * @return T
     */
    private static function copy(object $object): object
    {
        return unserialize(serialize($object));
    }

    private function queryBuilderFactory(): QueryBuilderFactoryInterface
    {
        $factory = $this->createMock(QueryBuilderFactoryInterface::class);
        $factory->method('create')->willReturnCallback(function (): QueryBuilder {
            $query = ['table' => null, 'where' => [], 'parameters' => []];
            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->method('delete')->willReturnCallback(function (string $table) use (&$query, &$queryBuilder) {
                $query['table'] = $table;
                return $queryBuilder;
            });
            $queryBuilder->method('where')->willReturnCallback(function (string $where) use (&$query, &$queryBuilder) {
                $query['where'][] = $where;
                return $queryBuilder;
            });
            $queryBuilder->method('andWhere')->willReturnCallback(function (string $where) use (&$query, &$queryBuilder) {
                $query['where'][] = $where;
                return $queryBuilder;
            });
            $queryBuilder->method('setParameters')->willReturnCallback(function (array $parameters) use (&$query, &$queryBuilder) {
                $query['parameters'] = $parameters;
                return $queryBuilder;
            });
            $queryBuilder->method('execute')->willReturnCallback(function () use (&$query): int {
                if ($this->failDeletes > 0) {
                    $this->failDeletes--;
                    throw new RuntimeException('lost connection');
                }
                $this->assertSame(['oxmodule = :module', 'oxshopid = :shopId'], $query['where']);
                $this->executedDeletes[] = [$query['table'], $query['parameters']['module'], $query['parameters']['shopId']];
                return 1;
            });

            return $queryBuilder;
        });

        return $factory;
    }
}
