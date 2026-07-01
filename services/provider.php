<?php
/**
 * @package    plg_jlsitemap_ishop
 * @author     Pavel Lange <pavel@ilange.ru>
 * @link       https://github.com/i-lange/plg_jlsitemap_ishop
 * @copyright  (C) 2026 Pavel Lange <https://ilange.ru>
 * @license    GNU General Public License version 2 or later
 */

defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Plugin\JLSitemap\Ishop\Extension\Ishop;

/**
 * Service Provider регистрирует плагин в DI-контейнере Joomla.
 *
 * Здесь мы создаем экземпляр плагина современным для Joomla 6 способом:
 * через диспетчер событий, настройки плагина, объект приложения и
 * DatabaseInterface. Такой подход не зависит от устаревших глобальных API.
 *
 * @since 1.0.0
 */
return new class () implements ServiceProviderInterface {
    /**
     * Регистрирует фабрику плагина в контейнере Joomla.
     *
     * @param   Container  $container  DI-контейнер Joomla
     *
     * @return  void
     * @since   1.0.0
     */
    public function register(Container $container)
    {
        $container->set(
            PluginInterface::class,
            static function (Container $container) {
                $dispatcher = $container->get(DispatcherInterface::class);
                $plugin     = new Ishop(
                    $dispatcher,
                    (array) PluginHelper::getPlugin('jlsitemap', 'ishop')
                );

                $plugin->setApplication(Factory::getApplication());
                $plugin->setDatabase($container->get(DatabaseInterface::class));

                return $plugin;
            }
        );
    }
};
