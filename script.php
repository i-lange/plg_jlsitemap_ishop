<?php
/**
 * @package    plg_jlsitemap_ishop
 * @author     Pavel Lange <pavel@ilange.ru>
 * @link       https://github.com/i-lange/plg_jlsitemap_ishop
 * @copyright  (C) 2026 Pavel Lange <https://ilange.ru>
 * @license    GNU General Public License version 2 or later
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScript;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

/**
 * Скрипт установки плагина JL Sitemap - iShop.
 *
 * Скрипт держит минимальные требования рядом с пакетом и автоматически
 * включает плагин после первичной установки, чтобы он сразу участвовал
 * в генерации карты сайта.
 *
 * @since 1.0.0
 */
class PlgJlsitemapIshopInstallerScript extends InstallerScript
{
    /**
     * Минимальная версия PHP для Joomla 6 и текущей кодовой базы.
     *
     * @var string
     * @since 1.0.0
     */
    protected $minimumPhp = '8.3';

    /**
     * Минимальная версия Joomla.
     *
     * @var string
     * @since 1.0.0
     */
    protected $minimumJoomla = '6.0.0';

    /**
     * Сообщает результат установки и включает плагин после install.
     *
     * @param   string            $type    Тип операции установщика
     * @param   InstallerAdapter  $parent  Адаптер установщика Joomla
     *
     * @return bool
     * @since 1.0.0
     */
    public function postflight(string $type, InstallerAdapter $parent): bool
    {
        $app = Factory::getApplication();

        if ($type === 'install') {
            $this->enablePlugin($parent);
            $app->enqueueMessage(Text::_('PLG_JLSITEMAP_ISHOP_INSTALL_OK'));

            return true;
        }

        if ($type === 'update') {
            $app->enqueueMessage(Text::_('PLG_JLSITEMAP_ISHOP_UPDATE_OK'));

            return true;
        }

        if ($type === 'uninstall') {
            $app->enqueueMessage(Text::_('PLG_JLSITEMAP_ISHOP_UNINSTALL_OK'), 'warning');
        }

        return true;
    }

    /**
     * Активирует установленный плагин в таблице расширений.
     *
     * @param   InstallerAdapter  $parent  Адаптер установщика Joomla
     *
     * @return void
     * @since 1.0.0
     */
    private function enablePlugin(InstallerAdapter $parent): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $plugin = (object) [
            'type'    => 'plugin',
            'element' => $parent->getElement(),
            'folder'  => (string) $parent->getParent()->manifest->attributes()['group'],
            'enabled' => 1,
        ];

        $db->updateObject('#__extensions', $plugin, ['type', 'element', 'folder']);
    }
}
