<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidSolutionCatalysts\PayPal\Core\Events;

use OxidEsales\DoctrineMigrationWrapper\MigrationsBuilder;
use OxidEsales\Eshop\Core\Module\ModuleCache;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\EshopCommunity\Internal\Framework\Database\QueryBuilderFactoryInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Cache\ModuleCacheServiceInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Bridge\ModuleConfigurationDaoBridgeInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Bridge\ModuleSettingBridgeInterface;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Setup\Bridge\ModuleActivationBridgeInterface;
use OxidEsales\EshopCommunity\Internal\Transition\Utility\ContextInterface;
use OxidSolutionCatalysts\PayPal\Core\ApplePay\ApplePayDomainAssociation;
use OxidSolutionCatalysts\PayPal\Core\Onboarding\Webhook;
use OxidSolutionCatalysts\PayPal\Core\Upgrade\ModuleIdUpgrade;
use OxidSolutionCatalysts\PayPal\Module;
use OxidSolutionCatalysts\PayPal\Service\ModuleSettings;
use OxidSolutionCatalysts\PayPal\Service\UserRepository;
use OxidSolutionCatalysts\PayPal\Traits\ServiceContainer;
use OxidSolutionCatalysts\PayPal\Service\StaticContent;
use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\BufferedOutput;

class Events
{
    use ServiceContainer;

    /**
     * Execute action on activate event
     */
    public static function onActivate(): void
    {
        // Until the move to o3_paypal has run, the old entry osc_paypal runs this code, and its
        // settings are not readable under o3_paypal yet: registering webhooks would fail with
        // empty credentials. The move itself activates o3_paypal and runs the steps below.
        if (!ModuleIdUpgrade::isRunning() && !self::isActiveAsCurrentModuleId()) {
            return;
        }

        // execute module migrations
        self::executeModuleMigrations();

        // install the Apple Pay domain association file when the shop has none
        self::ensureApplePayDomainAssociation();

        //add static contents and payment methods
        self::addStaticContents();

        //extend session required controller
        self::addRequireSession();

        //register PayPal webhooks
        self::registerWebhooks();
    }

    /**
     * Execute action on deactivate event
     *
     * @return void
     */
    public static function onDeactivate(): void
    {
        // clear Cache before deactivating the module
        self::cleanCache();
    }

    /**
     * Execute necessary module migrations on activate event
     *
     * @return void
     */
    private static function executeModuleMigrations(): void
    {
        // The module id move activates the module from inside a migration run, which runs
        // the remaining migrations itself.
        if (ModuleIdUpgrade::isRunning()) {
            return;
        }
        $migrations = (new MigrationsBuilder())->build();

        $output = new BufferedOutput();
        $migrations->setOutput($output);
        $neeedsUpdate = $migrations->execute('migrations:up-to-date', Module::MODULE_ID);

        if ($neeedsUpdate) {
            $migrations->execute('migrations:migrate', Module::MODULE_ID);
        }
    }

    /**
     * Whether o3_paypal is active in the current shop. False while the old entry osc_paypal is
     * activated before the move (for example by oe:module:apply-configuration): starting the move
     * from there would let the command deactivate o3_paypal from its stale configuration afterwards.
     * Fails open: without the container, the activation runs as before.
     * onActivate gets no shop id, so this checks the shop of the current request. O3-Shop CE has
     * one shop (ShopIdCalculator always returns 1), so that is the shop being activated.
     */
    private static function isActiveAsCurrentModuleId(): bool
    {
        try {
            return ContainerFactory::getInstance()->getContainer()
                ->get(ModuleActivationBridgeInterface::class)
                ->isActive(Module::MODULE_ID, Registry::getConfig()->getShopId());
        } catch (NotFoundExceptionInterface | ContainerExceptionInterface $exception) {
            return true;
        }
    }

    private static function ensureApplePayDomainAssociation(): void
    {
        if (function_exists('getShopBasePath') && !ApplePayDomainAssociation::ensureInstalled(getShopBasePath())) {
            Registry::getLogger()->warning(sprintf(
                __METHOD__ . ' - Could not install the Apple Pay domain association file into "%s", '
                . 'place "%s" there by hand.',
                ApplePayDomainAssociation::getTargetPath(getShopBasePath()),
                ApplePayDomainAssociation::getSourcePath()
            ));
        }
    }

    /**
     * Execute necessary module migrations on activate event
     *
     * @return void
     */
    private static function addStaticContents(): void
    {
        $service = self::getStaticContentService();
        if ($service) {
            $service->ensureStaticContents();
            $service->ensurePayPalPaymentMethods();
        }
    }

    /**
     * Execute necessary PayPal webhooks registration on activate event
     *
     * @return void
     */
    private static function registerWebhooks(): void
    {
        (oxNew(Webhook::class))->registerWebhooksWithErrorHandling();
    }

    /**
     * add details controller to requireSession
     */
    private static function addRequireSession(): void
    {
        $service = self::getModuleSettingsService();
        if ($service) {
            $service->addRequireSession();
        }
    }

    private static function getStaticContentService(): ?StaticContent
    {
        /*
        Normally I would fetch the StaticContents service like this:

        $service = ContainerFactory::getInstance()
            ->getContainer()
            ->get(StaticContent::class);

        But the services are not ready when the onActivate method is triggered.
        That's why I build the containers by hand as an exception.:
        */

        try {
            /** @var ContainerInterface $container */
            $container = ContainerFactory::getInstance()
                ->getContainer();
            /** @var QueryBuilderFactoryInterface $queryBuilderFactory */
            $queryBuilderFactory = $container->get(QueryBuilderFactoryInterface::class);
            $moduleSettings = self::getModuleSettingsService();

            return new StaticContent(
                $queryBuilderFactory,
                $moduleSettings
            );
        } catch (NotFoundExceptionInterface | ContainerExceptionInterface $e) {
            Registry::getUtilsView()->addErrorToDisplay('OSC_PAYPAL_INSTALLPROCESS_FAILED');
            return null;
        }
    }

    private static function getModuleSettingsService(): ?ModuleSettings
    {
        /*
        Normally I would fetch the StaticContents service like this:

        $service = ContainerFactory::getInstance()
            ->getContainer()
            ->get(ModuleSettings::class);

        But the services are not ready when the onActivate method is triggered.
        That's why I build the containers by hand as an exception.:
        */

        try {
            /** @var ContainerInterface $container */
            $container = ContainerFactory::getInstance()
                ->getContainer();
            /** @var ModuleSettingBridgeInterface $moduleSettingsBridge */
            $moduleSettingsBridge = $container->get(ModuleSettingBridgeInterface::class);
            /** @var ContextInterface $context */
            $context = $container->get(ContextInterface::class);
            /** @var ModuleConfigurationDaoBridgeInterface $moduleConfigurationDaoBridgeInterface */
            $moduleConfigurationDaoBridgeInterface = $container->get(ModuleConfigurationDaoBridgeInterface::class);
            /** @var LoggerInterface $logger */
            $logger = $container->get('OxidSolutionCatalysts\PayPal\Logger');

            $userRepository = $container->get(UserRepository::class);

            return new ModuleSettings(
                $moduleSettingsBridge,
                $context,
                $moduleConfigurationDaoBridgeInterface,
                $logger,
                $userRepository
            );
        } catch (NotFoundExceptionInterface | ContainerExceptionInterface $exception) {
            Registry::getUtilsView()->addErrorToDisplay('OSC_PAYPAL_INSTALLPROCESS_FAILED');
            Registry::getLogger()->error($exception->getMessage(), [$exception]);
            return null;
        }
    }

    private static function cleanCache(): void
    {
        try {
            /** @var ContainerInterface $container */
            $container = ContainerFactory::getInstance()
                ->getContainer();
            /** @var ModuleCacheServiceInterface $moduleCache */
            $moduleCache = $container->get(ModuleCacheServiceInterface::class);
            $moduleCache->invalidateModuleCache(Module::MODULE_ID, Registry::getConfig()->getShopId());
        } catch (NotFoundExceptionInterface | ContainerExceptionInterface $exception) {
            // do nothing
        }
    }
}
