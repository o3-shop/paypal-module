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

namespace O3\PayPal\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\EshopCommunity\Internal\Container\BootstrapContainerFactory;
use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use OxidEsales\EshopCommunity\Internal\Framework\Database\QueryBuilderFactoryInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Dao\ModuleConfigurationDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Dao\ProjectConfigurationDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Dao\ShopConfigurationDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Dao\ShopEnvironmentConfigurationDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Setting\SettingDaoInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Setup\Bridge\ModuleActivationBridgeInterface;
use OxidEsales\EshopCommunity\Internal\Transition\Utility\BasicContextInterface;
use OxidSolutionCatalysts\PayPal\Core\Upgrade\ModuleIdUpgrade;
use OxidSolutionCatalysts\PayPal\Module;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Moves an existing osc_paypal installation to the module id o3_paypal (o3-shop/o3-shop#281).
 * See ModuleIdUpgrade for what is moved.
 */
final class Version20261206120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move the PayPal module from the module id osc_paypal to o3_paypal';
    }

    public function up(Schema $schema): void
    {
        $bootstrapContainer = BootstrapContainerFactory::getBootstrapContainer();
        $context = $bootstrapContainer->get(BasicContextInterface::class);
        $legacyDirectory = $context->getModulesPath() . DIRECTORY_SEPARATOR . ModuleIdUpgrade::LEGACY_MODULE_PATH;
        if (
            !$this->hasLegacyModule($bootstrapContainer->get(ProjectConfigurationDaoInterface::class))
            && !file_exists($legacyDirectory)
            && !is_link($legacyDirectory)
        ) {
            $this->write("No installation of module '" . ModuleIdUpgrade::LEGACY_MODULE_ID . "' found. Nothing to move.");
            return;
        }

        // composer update runs migrations in a plain PHP process: the shop container
        // (module activation, oxNew) needs the shop bootstrap first.
        require_once $context->getSourcePath() . '/bootstrap.php';

        $container = ContainerFactory::getInstance()->getContainer();
        $method = __METHOD__;
        $upgrade = new ModuleIdUpgrade(
            $container->get(ShopConfigurationDaoInterface::class),
            $container->get(ModuleConfigurationDaoInterface::class),
            $container->get(ShopEnvironmentConfigurationDaoInterface::class),
            $container->get(ModuleActivationBridgeInterface::class),
            $container->get(SettingDaoInterface::class),
            $container->get(QueryBuilderFactoryInterface::class),
            new Filesystem(),
            $context->getModulesPath(),
            (string) Registry::getConfig()->getConfigParam('sCompileDir'),
            function (string $message, string $level) use ($method): void {
                $this->write($message);
                Registry::getLogger()->log($level, $method . ' - ' . $message);
            }
        );
        $upgrade->run();
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            "The move to module '" . Module::MODULE_ID . "' cannot be undone."
        );
    }

    private function hasLegacyModule(ProjectConfigurationDaoInterface $projectConfigurationDao): bool
    {
        foreach ($projectConfigurationDao->getConfiguration()->getShopConfigurations() as $shopConfiguration) {
            if ($shopConfiguration->hasModuleConfiguration(ModuleIdUpgrade::LEGACY_MODULE_ID)) {
                return true;
            }
        }

        return false;
    }
}
