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

namespace OxidSolutionCatalysts\PayPal\Core\Upgrade;

use OxidEsales\EshopCommunity\Internal\Framework\Database\QueryBuilderFactoryInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Dao\ModuleConfigurationDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Dao\ShopConfigurationDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Dao\ShopEnvironmentConfigurationDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\DataObject\ModuleConfiguration\ClassExtension;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\DataObject\ShopConfiguration;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Setting\Setting;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Setting\SettingDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Setup\Bridge\ModuleActivationBridgeInterface;
use OxidSolutionCatalysts\PayPal\Module;
use RuntimeException;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Moves a shop from the old module id osc_paypal to o3_paypal (o3-shop/o3-shop#281).
 *
 * Run by the migration Version20261206120000 on the composer update that brings the renamed
 * module. By then the shop has two module configurations: osc_paypal (old directory
 * osc/paypal, maybe active) and o3_paypal (new directory o3-shop/paypal, inactive), which
 * the composer plugin added. For every shop that still has osc_paypal it:
 *
 *  1. copies every osc_paypal setting value to o3_paypal (osc_paypal is the shop's real
 *     configuration until it is moved; o3_paypal only holds the metadata defaults),
 *  2. activates o3_paypal where osc_paypal is active; an inactive module stays inactive,
 *  3. deactivates osc_paypal,
 *  4. removes the osc_paypal module configuration and its leftover oxconfig and
 *     oxtplblocks rows.
 *
 * o3_paypal is activated before osc_paypal is deactivated, so a run that stops half way
 * (fatal error, killed process) leaves at least one of them active, and the next run
 * finishes the move with the activation state intact. A shop without osc_paypal is left
 * alone. Then it removes the old module directory and the osc_paypal cache directory. A
 * directory that can't be removed is reported and left for the admin; the migration also runs
 * when the old directory is left without configuration (a run that stopped after the last
 * configuration save), and removes it then.
 */
final class ModuleIdUpgrade
{
    public const LEGACY_MODULE_ID = 'osc_paypal';
    public const LEGACY_MODULE_PATH = 'osc/paypal';

    private static bool $running = false;

    private ShopConfigurationDaoInterface $shopConfigurationDao;
    private ModuleConfigurationDaoInterface $moduleConfigurationDao;
    private ShopEnvironmentConfigurationDaoInterface $shopEnvironmentConfigurationDao;
    private ModuleActivationBridgeInterface $moduleActivationBridge;
    private SettingDaoInterface $settingDao;
    private QueryBuilderFactoryInterface $queryBuilderFactory;
    private Filesystem $filesystem;
    private string $modulesPath;
    private string $compileDir;
    /** @var callable(string, string): void */
    private $log;

    /**
     * @param callable(string, string): void $log gets the message and its PSR-3 log level
     */
    public function __construct(
        ShopConfigurationDaoInterface $shopConfigurationDao,
        ModuleConfigurationDaoInterface $moduleConfigurationDao,
        ShopEnvironmentConfigurationDaoInterface $shopEnvironmentConfigurationDao,
        ModuleActivationBridgeInterface $moduleActivationBridge,
        SettingDaoInterface $settingDao,
        QueryBuilderFactoryInterface $queryBuilderFactory,
        Filesystem $filesystem,
        string $modulesPath,
        string $compileDir,
        callable $log
    ) {
        $this->shopConfigurationDao = $shopConfigurationDao;
        $this->moduleConfigurationDao = $moduleConfigurationDao;
        $this->shopEnvironmentConfigurationDao = $shopEnvironmentConfigurationDao;
        $this->moduleActivationBridge = $moduleActivationBridge;
        $this->settingDao = $settingDao;
        $this->queryBuilderFactory = $queryBuilderFactory;
        $this->filesystem = $filesystem;
        $this->modulesPath = $modulesPath;
        $this->compileDir = $compileDir;
        $this->log = $log;
    }

    /**
     * True while the move runs. Activating o3_paypal from the move calls the module's
     * onActivate, which must not start a second migration run (it would run the move again).
     */
    public static function isRunning(): bool
    {
        return self::$running;
    }

    public function run(): void
    {
        self::$running = true;
        try {
            foreach ($this->shopConfigurationDao->getAll() as $shopId => $shopConfiguration) {
                $this->moveShop((int) $shopId, $shopConfiguration);
            }
            $this->removeLegacyFiles();
        } finally {
            self::$running = false;
        }
    }

    private function moveShop(int $shopId, ShopConfiguration $shopConfiguration): void
    {
        if (!$shopConfiguration->hasModuleConfiguration(self::LEGACY_MODULE_ID)) {
            return;
        }
        if (!$shopConfiguration->hasModuleConfiguration(Module::MODULE_ID)) {
            throw new RuntimeException(sprintf(
                "Shop-ID '%d' has no configuration of module '%s', so module '%s' cannot be moved. Install it "
                . "with 'vendor/bin/oe-console oe:module:install-configuration source/modules/o3-shop/paypal' "
                . "and run 'vendor/bin/oe-eshop-db_migrate migrations:migrate' again.",
                $shopId,
                Module::MODULE_ID,
                self::LEGACY_MODULE_ID
            ));
        }

        $this->copySettings($shopId);

        if (
            $this->moduleActivationBridge->isActive(self::LEGACY_MODULE_ID, $shopId)
            && !$this->moduleActivationBridge->isActive(Module::MODULE_ID, $shopId)
        ) {
            $this->moduleActivationBridge->activate(Module::MODULE_ID, $shopId);
            $this->log(sprintf("Shop-ID '%d': activated module '%s'.", $shopId, Module::MODULE_ID));
        }
        if ($this->moduleActivationBridge->isActive(self::LEGACY_MODULE_ID, $shopId)) {
            $this->moduleActivationBridge->deactivate(self::LEGACY_MODULE_ID, $shopId);
            $this->log(sprintf("Shop-ID '%d': deactivated module '%s'.", $shopId, self::LEGACY_MODULE_ID));
        }

        // The rows go first: once the osc_paypal configuration is gone, a rerun skips this shop.
        $this->deleteLegacyRows($shopId);
        // Activation saved the shop configuration again, so read it fresh before removing the old entry.
        $shopConfiguration = $this->shopConfigurationDao->get($shopId);
        $this->deleteLegacyModuleConfiguration($shopConfiguration);
        $this->shopConfigurationDao->save($shopConfiguration, $shopId);
        $this->log(sprintf("Shop-ID '%d': removed the configuration of module '%s'.", $shopId, self::LEGACY_MODULE_ID));
    }

    /**
     * Both ids extend the same shop classes with the same module classes, and the class chain
     * holds each extension once. Deleting the osc_paypal configuration removes its extensions
     * from the chain, which would take o3_paypal's with them; keep those.
     */
    private function deleteLegacyModuleConfiguration(ShopConfiguration $shopConfiguration): void
    {
        $chain = $shopConfiguration->getClassExtensionsChain();
        $chainBefore = $chain->getChain();
        $keep = $this->extensionKeys(
            $shopConfiguration->getModuleConfiguration(Module::MODULE_ID)->getClassExtensions()
        );

        // deleteModuleConfiguration() throws when one of the module's extensions is not in the chain.
        $chain->addExtensions(
            $shopConfiguration->getModuleConfiguration(self::LEGACY_MODULE_ID)->getClassExtensions()
        );
        $shopConfiguration->deleteModuleConfiguration(self::LEGACY_MODULE_ID);

        $restored = [];
        $afterDelete = $chain->getChain();
        foreach ($chainBefore as $shopClass => $extensions) {
            $restored[$shopClass] = array_values(array_filter(
                $extensions,
                static fn (string $extension): bool => isset($keep[$shopClass . '|' . $extension])
                    || in_array($extension, $afterDelete[$shopClass] ?? [], true)
            ));
            if ($restored[$shopClass] === []) {
                unset($restored[$shopClass]);
            }
        }
        $chain->setChain($restored);
        // Appends any o3_paypal extension the chain did not have yet; present ones keep their place.
        $chain->addExtensions(
            $shopConfiguration->getModuleConfiguration(Module::MODULE_ID)->getClassExtensions()
        );
    }

    /**
     * @param ClassExtension[] $classExtensions
     * @return array<string, true>
     */
    private function extensionKeys(array $classExtensions): array
    {
        $keys = [];
        foreach ($classExtensions as $classExtension) {
            $keys[$classExtension->getShopClassName() . '|' . $classExtension->getModuleExtensionClassName()] = true;
        }

        return $keys;
    }

    private function copySettings(int $shopId): void
    {
        $legacy = $this->moduleConfigurationDao->get(self::LEGACY_MODULE_ID, $shopId);
        $target = $this->moduleConfigurationDao->get(Module::MODULE_ID, $shopId);

        $copied = [];
        foreach ($legacy->getModuleSettings() as $setting) {
            $name = $setting->getName();
            if ($target->hasModuleSetting($name)) {
                $copied[] = $target->getModuleSetting($name)->setValue($setting->getValue());
            }
        }
        $this->moduleConfigurationDao->save($target, $shopId);

        // An active o3_paypal reads its settings from oxconfig, which its activation filled with
        // the defaults: when the move runs from o3_paypal's own activation, or again after a run
        // that stopped half way.
        if ($this->moduleActivationBridge->isActive(Module::MODULE_ID, $shopId)) {
            foreach ($copied as $setting) {
                $this->settingDao->save($setting, Module::MODULE_ID, $shopId);
            }
        }

        $this->log(sprintf(
            "Shop-ID '%d': copied '%d' settings from module '%s' to '%s'.",
            $shopId,
            count($copied),
            self::LEGACY_MODULE_ID,
            Module::MODULE_ID
        ));
        $this->warnAboutEnvironmentOverrides($shopId, $copied);
    }

    /**
     * get() applies the overrides from var/configuration/environment/<id>.yaml, so overridden
     * values (often credentials) were copied and saved to var/configuration/shops/<id>.yaml
     * under o3_paypal. The override keys stay under osc_paypal, which the shop ignores once its
     * configuration is gone. Leaving them out of the copy is no option: o3_paypal's activation
     * would then write the defaults to oxconfig and PayPal would stop working.
     */
    /**
     * @param Setting[] $copied
     */
    private function warnAboutEnvironmentOverrides(int $shopId, array $copied): void
    {
        $environment = $this->shopEnvironmentConfigurationDao->get($shopId);
        $names = array_values(array_intersect(
            array_keys($environment['modules'][self::LEGACY_MODULE_ID]['moduleSettings'] ?? []),
            array_map(static fn (Setting $setting): string => $setting->getName(), $copied)
        ));
        if ($names === []) {
            return;
        }

        $this->log(sprintf(
            "Shop-ID '%d': settings '%s' of module '%s' come from 'var/configuration/environment/%d.yaml' "
            . "and were saved to 'var/configuration/shops/%d.yaml' under module '%s'. Rename '%s' to '%s' "
            . "in the environment file and remove the values from the shop file if they must not be stored there.",
            $shopId,
            implode(', ', $names),
            self::LEGACY_MODULE_ID,
            $shopId,
            $shopId,
            Module::MODULE_ID,
            self::LEGACY_MODULE_ID,
            Module::MODULE_ID
        ), 'warning');
    }

    private function deleteLegacyRows(int $shopId): void
    {
        $this->queryBuilderFactory->create()
            ->delete('oxconfig')
            ->where('oxmodule = :module')
            ->andWhere('oxshopid = :shopId')
            ->setParameters(['module' => 'module:' . self::LEGACY_MODULE_ID, 'shopId' => $shopId])
            ->execute();

        $this->queryBuilderFactory->create()
            ->delete('oxtplblocks')
            ->where('oxmodule = :module')
            ->andWhere('oxshopid = :shopId')
            ->setParameters(['module' => self::LEGACY_MODULE_ID, 'shopId' => $shopId])
            ->execute();
    }

    private function removeLegacyFiles(): void
    {
        $modulesPath = rtrim($this->modulesPath, '/\\');
        if ($modulesPath !== '') {
            $legacyDirectory = $modulesPath . DIRECTORY_SEPARATOR . self::LEGACY_MODULE_PATH;
            $vendorDirectory = dirname($legacyDirectory);
            if (is_link($vendorDirectory)) {
                // Removing osc/paypal through a linked osc/ would delete files outside the shop.
                $this->log(sprintf(
                    "Kept '%s': '%s' is a symlink. Remove it by hand.",
                    $legacyDirectory,
                    $vendorDirectory
                ), 'warning');
            } elseif ($this->filesystem->exists($legacyDirectory . DIRECTORY_SEPARATOR . '.git')) {
                $this->log(
                    sprintf("Kept '%s': it is a git checkout. Remove it by hand.", $legacyDirectory),
                    'warning'
                );
            } elseif ($this->filesystem->exists($legacyDirectory)) {
                $this->remove($legacyDirectory, 'old module directory');
            }

            if (is_dir($vendorDirectory) && !is_link($vendorDirectory) && $this->isEmptyDirectory($vendorDirectory)) {
                $this->remove($vendorDirectory, 'empty module vendor directory');
            }
        }

        $compileDir = rtrim($this->compileDir, '/\\');
        if ($compileDir !== '') {
            $cacheDirectory = $compileDir . DIRECTORY_SEPARATOR . self::LEGACY_MODULE_ID;
            if ($this->filesystem->exists($cacheDirectory)) {
                $this->remove($cacheDirectory, 'old cache directory');
            }
        }
    }

    /**
     * The settings are already moved at this point, so a directory that can't be removed (for
     * example one owned by the web server user) is reported, not treated as a failed move.
     */
    private function remove(string $path, string $what): void
    {
        try {
            $this->filesystem->remove($path);
            $this->log(sprintf("Removed the %s '%s'.", $what, $path));
        } catch (IOExceptionInterface $exception) {
            $this->log(sprintf(
                "Could not remove the %s '%s', remove it by hand: '%s'.",
                $what,
                $path,
                $exception->getMessage()
            ), 'warning');
        }
    }

    private function isEmptyDirectory(string $directory): bool
    {
        $entries = scandir($directory);

        return $entries !== false && array_diff($entries, ['.', '..']) === [];
    }

    private function log(string $message, string $level = 'info'): void
    {
        ($this->log)($message, $level);
    }
}
