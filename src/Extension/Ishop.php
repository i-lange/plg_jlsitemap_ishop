<?php
/**
 * @package    plg_jlsitemap_ishop
 * @author     Pavel Lange <pavel@ilange.ru>
 * @link       https://github.com/i-lange/plg_jlsitemap_ishop
 * @copyright  (C) 2026 Pavel Lange <https://ilange.ru>
 * @license    GNU General Public License version 2 or later
 */

namespace Joomla\Plugin\JLSitemap\Ishop\Extension;

defined('_JEXEC') or die;

use Ilange\Component\Ishop\Site\Helper\RouteHelper;
use Ilange\Component\Ishop\Site\Service\FilterRules;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;
use Joomla\Utilities\ArrayHelper;

/**
 * Плагин добавляет URL компонента com_ishop в JL Sitemap.
 *
 * Класс работает как адаптер между внутренними таблицами iShop и контрактом
 * JL Sitemap. JL Sitemap ожидает простые объекты со ссылкой, заголовком,
 * lastmod, priority, changefreq, изображениями и причинами исключения.
 *
 * @since 1.0.0
 */
final class Ishop extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    /**
     * Joomla автоматически загрузит языковые файлы плагина.
     *
     * @var bool
     * @since 1.0.0
     */
    protected $autoloadLanguage = true;

    /**
     * Сопоставление диапазонных колонок SEO-фильтра с query-параметрами.
     *
     * @var array<string, array{0: string, 1: string}>
     * @since 1.0.0
     */
    private const FILTER_RANGES = [
        'width'  => ['min_width', 'max_width'],
        'height' => ['min_height', 'max_height'],
        'depth'  => ['min_depth', 'max_depth'],
        'weight' => ['min_weight', 'max_weight'],
    ];

    /**
     * Список событий Joomla, на которые подписан плагин.
     *
     * @return array<string, string>
     * @since 1.0.0
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onGetUrls' => 'onGetUrls',
        ];
    }

    /**
     * Добавляет URL iShop в массив ссылок JL Sitemap.
     *
     * @param   Event  $event  Событие JL Sitemap
     *
     * @return void
     * @since 1.0.0
     */
    public function onGetUrls(Event $event): void
    {
        if (!ComponentHelper::isEnabled('com_ishop')) {
            return;
        }

        /**
         * Первый аргумент передается по ссылке и содержит будущий список URL.
         * Второй аргумент - Registry с нормализованными настройками JL Sitemap:
         * SEF, гостевые уровни доступа, robots сайта, мультиязычность и т.п.
         */
        [$urls, $config] = $event->getArguments();

        if (!$config instanceof Registry) {
            $config = new Registry($config);
        }

        if (!$this->params->get('categories_enable', 1)
            && !$this->params->get('products_enable', 1)
            && !$this->params->get('warehouses_enable', 1)
            && !$this->params->get('filters_enable', 1)) {
            $event->setArgument(0, $urls);

            return;
        }

        /**
         * bootComponent нужен, чтобы Joomla зарегистрировала namespace
         * компонента и site helper'ы вроде RouteHelper были доступны плагину.
         */
        $this->getApplication()->bootComponent('com_ishop');

        if ($this->params->get('categories_enable', 1)) {
            $urls = array_merge($urls, $this->getCategoryUrls($config));
        }

        if ($this->params->get('products_enable', 1)) {
            $urls = array_merge($urls, $this->getProductUrls($config));
        }

        if ($this->params->get('warehouses_enable', 1)) {
            $urls = array_merge($urls, $this->getWarehouseUrls($config));
        }

        if ($this->params->get('filters_enable', 1)) {
            $urls = array_merge($urls, $this->getFilterUrls($config));
        }

        $event->setArgument(0, $urls);
    }

    /**
     * Формирует URL категорий товаров iShop.
     *
     * @param   Registry  $config  Настройки генерации JL Sitemap
     *
     * @return array<int, object>
     * @since 1.0.0
     */
    private function getCategoryUrls(Registry $config): array
    {
        $db            = $this->getDatabase();
        $multilanguage = (bool) $config->get('multilanguage', false);

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('c.id'),
                $db->quoteName('c.title'),
                $db->quoteName('c.published'),
                $db->quoteName('c.access'),
                $db->quoteName('c.metadata'),
                $db->quoteName('c.params'),
                $db->quoteName('c.language'),
                $db->quoteName('c.created_time'),
                $db->quoteName('c.modified_time'),
            ])
            ->from($db->quoteName('#__categories', 'c'))
            ->where($db->quoteName('c.extension') . ' = ' . $db->quote('com_ishop'))
            ->order($db->quoteName('c.lft') . ' ASC');

        // Для hreflang берем ключ языковой связи Joomla, если связи включены.
        if ($multilanguage) {
            $query->select($db->quoteName('assoc.key', 'association'))
                ->join(
                    'LEFT',
                    $db->quoteName('#__associations', 'assoc') .
                    ' ON ' . $db->quoteName('assoc.id') . ' = ' . $db->quoteName('c.id') .
                    ' AND ' . $db->quoteName('assoc.context') . ' = ' . $db->quote('com_categories.item')
                );
        }

        $rows = (array) $db->setQuery($query)->loadObjectList();

        $items      = [];
        $alternates = [];

        foreach ($rows as $row) {
            $language = (string) ($row->language ?? '*');
            $loc      = $this->getCategoryRoute((int) $row->id, $language, $multilanguage);
            $exclude  = $this->getCategoryExclude($row, $config);

            if ($loc === '') {
                $exclude[] = $this->createExclude(
                    'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY',
                    'PLG_JLSITEMAP_ISHOP_EXCLUDE_EMPTY_ROUTE'
                );
            }

            $item = $this->createUrlItem(
                Text::_('PLG_JLSITEMAP_ISHOP_TYPE_CATEGORY'),
                (string) $row->title,
                $loc,
                $this->params->get('categories_changefreq', $config->get('changefreq', 'weekly')),
                $this->params->get('categories_priority', $config->get('priority', '0.5')),
                $this->getLastmod($row->modified_time ?? null, $row->created_time ?? null),
                $exclude
            );

            if ($this->params->get('categories_images_enable', 1)) {
                $item->images = $this->getCategoryImages($row->params ?? '');
            }

            if ($multilanguage && !empty($row->association)) {
                $item->alternates = (string) $row->association;

                if (empty($exclude) && $this->isLanguageCode($language)) {
                    $alternates[$row->association][$language] = $loc;
                }
            }

            $items[] = $item;
        }

        $this->applyAlternates($items, $alternates);

        return $items;
    }

    /**
     * Формирует URL карточек товаров iShop.
     *
     * @param   Registry  $config  Настройки генерации JL Sitemap
     *
     * @return array<int, object>
     * @since 1.0.0
     */
    private function getProductUrls(Registry $config): array
    {
        $db            = $this->getDatabase();
        $multilanguage = (bool) $config->get('multilanguage', false);

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('p.id'),
                $db->quoteName('p.title'),
                $db->quoteName('p.alias'),
                $db->quoteName('p.state'),
                $db->quoteName('p.catid'),
                $db->quoteName('p.created'),
                $db->quoteName('p.modified'),
                $db->quoteName('p.publish_up'),
                $db->quoteName('p.publish_down'),
                $db->quoteName('p.images'),
                $db->quoteName('p.metadata'),
                $db->quoteName('p.access'),
                $db->quoteName('p.language'),
                $db->quoteName('c.published', 'category_published'),
                $db->quoteName('c.access', 'category_access'),
                $db->quoteName('c.title', 'category_title'),
                $db->quoteName('prefixes.title', 'prefix_title'),
                $db->quoteName('manufacturers.title', 'manufacturer_title'),
            ])
            ->from($db->quoteName('#__ishop_products', 'p'))
            ->join(
                'LEFT',
                $db->quoteName('#__categories', 'c') .
                ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('p.catid') .
                ' AND ' . $db->quoteName('c.extension') . ' = ' . $db->quote('com_ishop')
            )
            ->join(
                'LEFT',
                $db->quoteName('#__ishop_prefixes', 'prefixes') .
                ' ON ' . $db->quoteName('prefixes.id') . ' = ' . $db->quoteName('p.prefix_id')
            )
            ->join(
                'LEFT',
                $db->quoteName('#__ishop_manufacturers', 'manufacturers') .
                ' ON ' . $db->quoteName('manufacturers.id') . ' = ' . $db->quoteName('p.manufacturer_id')
            )
            ->order($db->quoteName('p.ordering') . ' ASC, ' . $db->quoteName('p.id') . ' ASC');

        // Товары iShop поддерживают associations с контекстом com_ishop.product.
        if ($multilanguage) {
            $query->select($db->quoteName('assoc.key', 'association'))
                ->join(
                    'LEFT',
                    $db->quoteName('#__associations', 'assoc') .
                    ' ON ' . $db->quoteName('assoc.id') . ' = ' . $db->quoteName('p.id') .
                    ' AND ' . $db->quoteName('assoc.context') . ' = ' . $db->quote('com_ishop.product')
                );
        }

        $rows = (array) $db->setQuery($query)->loadObjectList();

        $items      = [];
        $alternates = [];

        foreach ($rows as $row) {
            $language = (string) ($row->language ?? '*');
            $loc      = $this->getProductRoute((int) $row->id, (int) $row->catid, $language, $multilanguage);
            $exclude  = $this->getProductExclude($row, $config);
            $title    = $this->getProductTitle($row);

            if ($loc === '') {
                $exclude[] = $this->createExclude(
                    'PLG_JLSITEMAP_ISHOP_EXCLUDE_PRODUCT',
                    'PLG_JLSITEMAP_ISHOP_EXCLUDE_EMPTY_ROUTE'
                );
            }

            $item = $this->createUrlItem(
                Text::_('PLG_JLSITEMAP_ISHOP_TYPE_PRODUCT'),
                $title,
                $loc,
                $this->params->get('products_changefreq', $config->get('changefreq', 'weekly')),
                $this->params->get('products_priority', $config->get('priority', '0.5')),
                $this->getLastmod($row->modified ?? null, $row->created ?? null),
                $exclude
            );

            if ($this->params->get('products_images_enable', 1)) {
                $item->images = $this->getIshopImages($row->images ?? '');
            }

            if ($multilanguage && !empty($row->association)) {
                $item->alternates = (string) $row->association;

                if (empty($exclude) && $this->isLanguageCode($language)) {
                    $alternates[$row->association][$language] = $loc;
                }
            }

            $items[] = $item;
        }

        $this->applyAlternates($items, $alternates);

        return $items;
    }

    /**
     * Формирует URL магазинов и пунктов выдачи iShop.
     *
     * @param   Registry  $config  Настройки генерации JL Sitemap
     *
     * @return array<int, object>
     * @since 1.0.0
     */
    private function getWarehouseUrls(Registry $config): array
    {
        $db            = $this->getDatabase();
        $multilanguage = (bool) $config->get('multilanguage', false);

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('w.id'),
                $db->quoteName('w.title'),
                $db->quoteName('w.state'),
                $db->quoteName('w.point'),
                $db->quoteName('w.images'),
                $db->quoteName('w.created'),
                $db->quoteName('w.modified'),
                $db->quoteName('w.language'),
            ])
            ->from($db->quoteName('#__ishop_warehouses', 'w'))
            ->where($db->quoteName('w.point') . ' = 1')
            ->order($db->quoteName('w.ordering') . ' ASC, ' . $db->quoteName('w.id') . ' ASC');

        // На случай если для складов позже появятся associations, плагин уже
        // умеет подхватить hreflang по ожидаемому контексту com_ishop.warehouse.
        if ($multilanguage) {
            $query->select($db->quoteName('assoc.key', 'association'))
                ->join(
                    'LEFT',
                    $db->quoteName('#__associations', 'assoc') .
                    ' ON ' . $db->quoteName('assoc.id') . ' = ' . $db->quoteName('w.id') .
                    ' AND ' . $db->quoteName('assoc.context') . ' = ' . $db->quote('com_ishop.warehouse')
                );
        }

        $rows = (array) $db->setQuery($query)->loadObjectList();

        $items      = [];
        $alternates = [];

        foreach ($rows as $row) {
            $language = (string) ($row->language ?? '*');
            $loc      = $this->getWarehouseRoute((int) $row->id, $language, $multilanguage);
            $exclude  = $this->getWarehouseExclude($row);

            if ($loc === '') {
                $exclude[] = $this->createExclude(
                    'PLG_JLSITEMAP_ISHOP_EXCLUDE_WAREHOUSE',
                    'PLG_JLSITEMAP_ISHOP_EXCLUDE_EMPTY_ROUTE'
                );
            }

            $item = $this->createUrlItem(
                Text::_('PLG_JLSITEMAP_ISHOP_TYPE_WAREHOUSE'),
                (string) $row->title,
                $loc,
                $this->params->get('warehouses_changefreq', $config->get('changefreq', 'weekly')),
                $this->params->get('warehouses_priority', $config->get('priority', '0.5')),
                $this->getLastmod($row->modified ?? null, $row->created ?? null),
                $exclude
            );

            if ($this->params->get('warehouses_images_enable', 1)) {
                $item->images = $this->getIshopImages($row->images ?? '');
            }

            if ($multilanguage && !empty($row->association)) {
                $item->alternates = (string) $row->association;

                if (empty($exclude) && $this->isLanguageCode($language)) {
                    $alternates[$row->association][$language] = $loc;
                }
            }

            $items[] = $item;
        }

        $this->applyAlternates($items, $alternates);

        return $items;
    }

    /**
     * Формирует URL опубликованных SEO-страниц фильтра iShop.
     *
     * @param   Registry  $config  Настройки генерации JL Sitemap
     *
     * @return array<int, object>
     * @since 1.0.0
     */
    private function getFilterUrls(Registry $config): array
    {
        $db            = $this->getDatabase();
        $multilanguage = (bool) $config->get('multilanguage', false);

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('f.id'),
                $db->quoteName('f.category_id'),
                $db->quoteName('f.manufacturers'),
                $db->quoteName('f.ishop_fields'),
                $db->quoteName('f.min_width'),
                $db->quoteName('f.max_width'),
                $db->quoteName('f.min_height'),
                $db->quoteName('f.max_height'),
                $db->quoteName('f.min_depth'),
                $db->quoteName('f.max_depth'),
                $db->quoteName('f.min_weight'),
                $db->quoteName('f.max_weight'),
                $db->quoteName('f.filter_key'),
                $db->quoteName('f.heading'),
                $db->quoteName('f.metatitle'),
                $db->quoteName('f.state'),
                $db->quoteName('f.created'),
                $db->quoteName('f.modified'),
                $db->quoteName('f.language'),
                $db->quoteName('c.title', 'category_title'),
                $db->quoteName('c.published', 'category_published'),
                $db->quoteName('c.access', 'category_access'),
                $db->quoteName('c.metadata', 'category_metadata'),
                $db->quoteName('c.language', 'category_language'),
            ])
            ->from($db->quoteName('#__ishop_filters', 'f'))
            ->join(
                'LEFT',
                $db->quoteName('#__categories', 'c') .
                ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('f.category_id') .
                ' AND ' . $db->quoteName('c.extension') . ' = ' . $db->quote('com_ishop')
            )
            ->where($db->quoteName('f.state') . ' = 1')
            ->order($db->quoteName('f.ordering') . ' ASC, ' . $db->quoteName('f.id') . ' ASC');

        // SEO-фильтры группируем по языковой связи категории и filter_key:
        // так hreflang сможет связать фильтры переведенных категорий.
        if ($multilanguage) {
            $query->select($db->quoteName('assoc.key', 'category_association'))
                ->join(
                    'LEFT',
                    $db->quoteName('#__associations', 'assoc') .
                    ' ON ' . $db->quoteName('assoc.id') . ' = ' . $db->quoteName('c.id') .
                    ' AND ' . $db->quoteName('assoc.context') . ' = ' . $db->quote('com_categories.item')
                );
        }

        $rows = (array) $db->setQuery($query)->loadObjectList();

        $items      = [];
        $alternates = [];

        foreach ($rows as $row) {
            $language = (string) ($row->language ?? '*');
            $loc      = $this->getFilterRoute($row, $language, $multilanguage);
            $exclude  = $this->getFilterExclude($row, $config);
            $title    = $this->getFilterTitle($row);
            $groupKey = $this->getFilterAlternateKey($row);

            if ($loc === '') {
                $exclude[] = $this->createExclude(
                    'PLG_JLSITEMAP_ISHOP_EXCLUDE_FILTER',
                    'PLG_JLSITEMAP_ISHOP_EXCLUDE_EMPTY_ROUTE'
                );
            }

            $item = $this->createUrlItem(
                Text::_('PLG_JLSITEMAP_ISHOP_TYPE_FILTER'),
                $title,
                $loc,
                $this->params->get('filters_changefreq', $config->get('changefreq', 'weekly')),
                $this->params->get('filters_priority', $config->get('priority', '0.5')),
                $this->getLastmod($row->modified ?? null, $row->created ?? null),
                $exclude
            );

            if ($multilanguage && $groupKey !== '') {
                $item->alternates = $groupKey;

                /**
                 * Записи SEO-фильтра с language="*" являются универсальными.
                 * Для hreflang используем язык самой записи, а если он общий,
                 * подставляем язык категории. Так универсальный фильтр переведенной
                 * категории не потеряется в наборе alternate-ссылок.
                 */
                $alternateLanguage = $this->getFilterAlternateLanguage($row);

                if (empty($exclude) && $alternateLanguage !== '') {
                    $alternates[$groupKey][$alternateLanguage] = $loc;
                }
            }

            $items[] = $item;
        }

        $this->applyAlternates($items, $alternates);

        return $items;
    }

    /**
     * Собирает причины исключения категории из итоговой sitemap.
     *
     * @param   object    $row     Строка категории
     * @param   Registry  $config  Настройки генерации JL Sitemap
     *
     * @return array<int, array{type: string, msg: string}>
     * @since 1.0.0
     */
    private function getCategoryExclude(object $row, Registry $config): array
    {
        $exclude = [];

        if ((int) $row->published !== 1) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_UNPUBLISHED'
            );
        }

        if (!$this->isGuestAccess((int) $row->access, $config)) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_ACCESS'
            );
        }

        if ($this->hasNoindex($row->metadata ?? '', $config)) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_ROBOTS'
            );
        }

        return $exclude;
    }

    /**
     * Собирает причины исключения товара из итоговой sitemap.
     *
     * @param   object    $row     Строка товара
     * @param   Registry  $config  Настройки генерации JL Sitemap
     *
     * @return array<int, array{type: string, msg: string}>
     * @since 1.0.0
     */
    private function getProductExclude(object $row, Registry $config): array
    {
        $exclude  = [];
        $nullDate = $this->getDatabase()->getNullDate();
        $now      = Factory::getDate('now')->toUnix();

        if ((int) $row->state !== 1) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_PRODUCT',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_UNPUBLISHED'
            );
        }

        if ((int) ($row->category_published ?? 0) !== 1) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY_UNPUBLISHED'
            );
        }

        if (!$this->isGuestAccess((int) $row->access, $config)) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_PRODUCT',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_ACCESS'
            );
        }

        if (!$this->isGuestAccess((int) ($row->category_access ?? 0), $config)) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY_ACCESS'
            );
        }

        if ($this->hasNoindex($row->metadata ?? '', $config)) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_PRODUCT',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_ROBOTS'
            );
        }

        if ($this->isFutureDate($row->publish_up ?? null, $nullDate, $now)) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_PRODUCT',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_PUBLISH_UP'
            );
        }

        if ($this->isPastDate($row->publish_down ?? null, $nullDate, $now)) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_PRODUCT',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_PUBLISH_DOWN'
            );
        }

        return $exclude;
    }

    /**
     * Собирает причины исключения магазина/ПВЗ.
     *
     * @param   object  $row  Строка склада
     *
     * @return array<int, array{type: string, msg: string}>
     * @since 1.0.0
     */
    private function getWarehouseExclude(object $row): array
    {
        $exclude = [];

        if ((int) $row->state !== 1) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_WAREHOUSE',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_UNPUBLISHED'
            );
        }

        if ((int) $row->point !== 1) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_WAREHOUSE',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_NOT_POINT'
            );
        }

        return $exclude;
    }

    /**
     * Собирает причины исключения SEO-страницы фильтра.
     *
     * @param   object    $row     Строка SEO-фильтра
     * @param   Registry  $config  Настройки генерации JL Sitemap
     *
     * @return array<int, array{type: string, msg: string}>
     * @since 1.0.0
     */
    private function getFilterExclude(object $row, Registry $config): array
    {
        $exclude = [];

        if ((int) $row->state !== 1) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_FILTER',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_UNPUBLISHED'
            );
        }

        if ((int) ($row->category_published ?? 0) !== 1) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY_UNPUBLISHED'
            );
        }

        if (!$this->isGuestAccess((int) ($row->category_access ?? 0), $config)) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY_ACCESS'
            );
        }

        if ($this->hasNoindex($row->category_metadata ?? '', $config)) {
            $exclude[] = $this->createExclude(
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_CATEGORY',
                'PLG_JLSITEMAP_ISHOP_EXCLUDE_ROBOTS'
            );
        }

        return $exclude;
    }

    /**
     * Создает объект URL в формате, который понимает JL Sitemap.
     *
     * @param   string  $type        Тип записи
     * @param   string  $title       Заголовок
     * @param   string  $loc         Внутренний Joomla URL
     * @param   mixed   $changefreq  Частота обновления
     * @param   mixed   $priority    Приоритет
     * @param   mixed   $lastmod     Дата изменения или false
     * @param   array   $exclude     Причины исключения
     *
     * @return object
     * @since 1.0.0
     */
    private function createUrlItem(
        string $type,
        string $title,
        string $loc,
        mixed $changefreq,
        mixed $priority,
        mixed $lastmod,
        array $exclude = []
    ): object {
        $item             = new \stdClass();
        $item->type       = $type;
        $item->title      = $title;
        $item->loc        = $loc;
        $item->changefreq = (string) $changefreq;
        $item->priority   = (string) $priority;
        $item->lastmod    = $lastmod;
        $item->exclude    = !empty($exclude) ? $exclude : false;
        $item->alternates = false;
        $item->images     = false;

        return $item;
    }

    /**
     * Создает одну причину исключения для debug-режима JL Sitemap.
     *
     * @param   string  $typeKey  Языковая константа типа
     * @param   string  $msgKey   Языковая константа сообщения
     *
     * @return array{type: string, msg: string}
     * @since 1.0.0
     */
    private function createExclude(string $typeKey, string $msgKey): array
    {
        return [
            'type' => Text::_($typeKey),
            'msg'  => Text::_($msgKey),
        ];
    }

    /**
     * Подставляет реальные hreflang-ссылки вместо временного ключа связи.
     *
     * @param   array<int, object>  $items       Список URL
     * @param   array<string, array<string, string>>  $alternates  Карта языковых URL
     *
     * @return void
     * @since 1.0.0
     */
    private function applyAlternates(array &$items, array $alternates): void
    {
        if (empty($alternates)) {
            return;
        }

        foreach ($items as $item) {
            if (!is_string($item->alternates) || !isset($alternates[$item->alternates])) {
                $item->alternates = false;
                continue;
            }

            $item->alternates = $alternates[$item->alternates];
        }
    }

    /**
     * Проверяет, доступен ли уровень доступа гостю.
     *
     * @param   int       $access  ID уровня доступа
     * @param   Registry  $config  Настройки генерации JL Sitemap
     *
     * @return bool
     * @since 1.0.0
     */
    private function isGuestAccess(int $access, Registry $config): bool
    {
        $guestAccess = ArrayHelper::toInteger((array) $config->get('guestAccess', [1]));

        return in_array($access, $guestAccess, true);
    }

    /**
     * Проверяет meta robots записи на директиву noindex.
     *
     * @param   mixed     $metadata  Сырые metadata из БД
     * @param   Registry  $config    Настройки генерации JL Sitemap
     *
     * @return bool
     * @since 1.0.0
     */
    private function hasNoindex(mixed $metadata, Registry $config): bool
    {
        $registry = new Registry((string) $metadata);
        $robots   = trim((string) $registry->get('robots', ''));

        if ($robots === '') {
            $robots = (string) $config->get('siteRobots', '');
        }

        return $robots !== '' && preg_match('/\bnoindex\b/i', $robots) === 1;
    }

    /**
     * Возвращает дату изменения, пригодную для JL Sitemap.
     *
     * @param   mixed  $modified  Дата изменения
     * @param   mixed  $created   Дата создания
     *
     * @return string|false
     * @since 1.0.0
     */
    private function getLastmod(mixed $modified, mixed $created = null): string|false
    {
        $nullDate = $this->getDatabase()->getNullDate();

        foreach ([$modified, $created] as $date) {
            $date = trim((string) $date);

            if ($date !== '' && $date !== $nullDate && $date !== '0000-00-00 00:00:00') {
                return $date;
            }
        }

        return false;
    }

    /**
     * Проверяет дату начала публикации.
     *
     * @param   mixed   $date      Дата из БД
     * @param   string  $nullDate  Нулевая дата БД
     * @param   int     $now       Текущее время Unix
     *
     * @return bool
     * @since 1.0.0
     */
    private function isFutureDate(mixed $date, string $nullDate, int $now): bool
    {
        $date = trim((string) $date);

        return $date !== '' && $date !== $nullDate && Factory::getDate($date)->toUnix() > $now;
    }

    /**
     * Проверяет дату окончания публикации.
     *
     * @param   mixed   $date      Дата из БД
     * @param   string  $nullDate  Нулевая дата БД
     * @param   int     $now       Текущее время Unix
     *
     * @return bool
     * @since 1.0.0
     */
    private function isPastDate(mixed $date, string $nullDate, int $now): bool
    {
        $date = trim((string) $date);

        return $date !== '' && $date !== $nullDate && Factory::getDate($date)->toUnix() < $now;
    }

    /**
     * Возвращает маршрут категории iShop.
     *
     * @param   int     $id             ID категории
     * @param   string  $language       Код языка
     * @param   bool    $multilanguage  Включена ли мультиязычность
     *
     * @return string
     * @since 1.0.0
     */
    private function getCategoryRoute(int $id, string $language, bool $multilanguage): string
    {
        if ($id <= 0) {
            return '';
        }

        if (class_exists(RouteHelper::class)) {
            return RouteHelper::getCategoryRoute($id, $multilanguage ? $language : null);
        }

        return 'index.php?option=com_ishop&view=category&id=' . $id .
            ($multilanguage && $this->isLanguageCode($language) ? '&lang=' . $language : '');
    }

    /**
     * Возвращает маршрут товара iShop.
     *
     * @param   int     $id             ID товара
     * @param   int     $catid          ID категории товара
     * @param   string  $language       Код языка
     * @param   bool    $multilanguage  Включена ли мультиязычность
     *
     * @return string
     * @since 1.0.0
     */
    private function getProductRoute(int $id, int $catid, string $language, bool $multilanguage): string
    {
        if ($id <= 0) {
            return '';
        }

        if (class_exists(RouteHelper::class)) {
            return RouteHelper::getProductRoute($id, $catid, $multilanguage ? $language : null);
        }

        return 'index.php?option=com_ishop&view=product&id=' . $id .
            ($catid > 1 ? '&catid=' . $catid : '') .
            ($multilanguage && $this->isLanguageCode($language) ? '&lang=' . $language : '');
    }

    /**
     * Возвращает маршрут магазина/ПВЗ iShop.
     *
     * @param   int     $id             ID склада
     * @param   string  $language       Код языка
     * @param   bool    $multilanguage  Включена ли мультиязычность
     *
     * @return string
     * @since 1.0.0
     */
    private function getWarehouseRoute(int $id, string $language, bool $multilanguage): string
    {
        if ($id <= 0) {
            return '';
        }

        if (class_exists(RouteHelper::class)) {
            return RouteHelper::getWarehouseRoute($id, $multilanguage ? $language : null);
        }

        return 'index.php?option=com_ishop&view=warehouse&id=' . $id .
            ($multilanguage && $this->isLanguageCode($language) ? '&lang=' . $language : '');
    }

    /**
     * Собирает внутренний Joomla URL SEO-страницы фильтра.
     *
     * @param   object  $row            Строка SEO-фильтра
     * @param   string  $language       Код языка
     * @param   bool    $multilanguage  Включена ли мультиязычность
     *
     * @return string
     * @since 1.0.0
     */
    private function getFilterRoute(object $row, string $language, bool $multilanguage): string
    {
        $categoryId = (int) $row->category_id;

        if ($categoryId <= 0) {
            return '';
        }

        $query   = [
            'option'       => 'com_ishop',
            'view'         => 'category',
            'id'           => $categoryId,
            // В non-SEF режиме модель категории должна читать фильтр из URL,
            // а не из session-state последнего посетителя.
            'filter_route' => 1,
        ];
        $filters = [
            'manufacturers' => $this->decodeIntegerList($row->manufacturers ?? ''),
            'ishop_fields'  => $this->decodeJsonArray($row->ishop_fields ?? ''),
        ];

        if ($multilanguage && $this->isLanguageCode($language)) {
            $query['lang'] = $language;
        }

        foreach (self::FILTER_RANGES as [$minKey, $maxKey]) {
            $filters[$minKey] = (int) ($row->{$minKey} ?? 0);
            $filters[$maxKey] = (int) ($row->{$maxKey} ?? 0);
        }

        /**
         * Используем нормализацию самого com_ishop, чтобы sitemap получал
         * те же значения, из которых фронтенд строит SEO-сегменты фильтра.
         * Route::link() вызовет роутер позднее уже внутри JL Sitemap.
         */
        if (class_exists(FilterRules::class)) {
            $filters = FilterRules::normalizeFilterInput($filters);
        }

        return 'index.php?' . http_build_query(array_merge($query, $filters), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Возвращает человекочитаемый заголовок товара.
     *
     * @param   object  $row  Строка товара
     *
     * @return string
     * @since 1.0.0
     */
    private function getProductTitle(object $row): string
    {
        $parts = [
            trim((string) ($row->prefix_title ?? '')),
            trim((string) ($row->manufacturer_title ?? '')),
            trim((string) ($row->title ?? '')),
        ];

        return trim(implode(' ', array_filter($parts)));
    }

    /**
     * Возвращает заголовок SEO-фильтра.
     *
     * @param   object  $row  Строка SEO-фильтра
     *
     * @return string
     * @since 1.0.0
     */
    private function getFilterTitle(object $row): string
    {
        foreach ([$row->heading ?? '', $row->metatitle ?? '', $row->category_title ?? ''] as $title) {
            $title = trim((string) $title);

            if ($title !== '') {
                return $title;
            }
        }

        return Text::_('PLG_JLSITEMAP_ISHOP_TYPE_FILTER');
    }

    /**
     * Возвращает ключ группы hreflang для SEO-фильтра.
     *
     * @param   object  $row  Строка SEO-фильтра
     *
     * @return string
     * @since 1.0.0
     */
    private function getFilterAlternateKey(object $row): string
    {
        $filterKey = trim((string) ($row->filter_key ?? ''));

        if ($filterKey === '') {
            return '';
        }

        $categoryKey = !empty($row->category_association)
            ? (string) $row->category_association
            : 'category:' . (int) $row->category_id;

        return $categoryKey . ':' . $filterKey;
    }

    /**
     * Возвращает язык, который можно использовать в hreflang SEO-фильтра.
     *
     * @param   object  $row  Строка SEO-фильтра
     *
     * @return string
     * @since 1.0.0
     */
    private function getFilterAlternateLanguage(object $row): string
    {
        $language = (string) ($row->language ?? '*');

        if ($this->isLanguageCode($language)) {
            return $language;
        }

        $categoryLanguage = (string) ($row->category_language ?? '*');

        return $this->isLanguageCode($categoryLanguage) ? $categoryLanguage : '';
    }

    /**
     * Извлекает изображение категории из params категории Joomla.
     *
     * @param   mixed  $params  JSON/Registry params категории
     *
     * @return array<int, string>|false
     * @since 1.0.0
     */
    private function getCategoryImages(mixed $params): array|false
    {
        $registry = new Registry((string) $params);
        $image    = (string) $registry->get('image', '');

        return $this->normalizeImageList([$image]);
    }

    /**
     * Извлекает изображения из поля images товаров и складов iShop.
     *
     * @param   mixed  $images  JSON/Registry images
     *
     * @return array<int, string>|false
     * @since 1.0.0
     */
    private function getIshopImages(mixed $images): array|false
    {
        $registry = new Registry((string) $images);
        $data     = $registry->toArray();
        $paths    = [];

        foreach (['image_main', 'image_small'] as $key) {
            if (!empty($data[$key])) {
                $paths[] = $data[$key];
            }
        }

        $more = $data['image_more'] ?? [];

        if (is_object($more)) {
            $more = (array) $more;
        }

        if (is_array($more)) {
            foreach ($more as $row) {
                if (is_object($row)) {
                    $row = (array) $row;
                }

                if (is_array($row) && !empty($row['image_item'])) {
                    $paths[] = $row['image_item'];
                }
            }
        }

        return $this->normalizeImageList($paths);
    }

    /**
     * Нормализует список изображений в абсолютные URL.
     *
     * @param   array<int, mixed>  $paths  Сырые пути изображений
     *
     * @return array<int, string>|false
     * @since 1.0.0
     */
    private function normalizeImageList(array $paths): array|false
    {
        $images = [];

        foreach ($paths as $path) {
            $url = $this->normalizeImageUrl($path);

            if ($url !== '') {
                $images[] = $url;
            }
        }

        $images = array_values(array_unique($images));

        return !empty($images) ? $images : false;
    }

    /**
     * Преобразует путь изображения в абсолютный URL.
     *
     * @param   mixed  $path  Сырой путь из БД
     *
     * @return string
     * @since 1.0.0
     */
    private function normalizeImageUrl(mixed $path): string
    {
        $path = trim((string) $path);

        if ($path === '' || str_starts_with($path, 'data:')) {
            return '';
        }

        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        if (str_starts_with($path, '//')) {
            return Uri::getInstance()->getScheme() . ':' . $path;
        }

        return rtrim(Uri::root(), '/') . '/' . ltrim($path, '/');
    }

    /**
     * Декодирует JSON-строку в массив.
     *
     * @param   mixed  $value  JSON или массив
     *
     * @return array
     * @since 1.0.0
     */
    private function decodeJsonArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_object($value)) {
            return (array) $value;
        }

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Декодирует JSON/CSV/скаляр в список integer ID.
     *
     * @param   mixed  $value  Сырые ID
     *
     * @return array<int, int>
     * @since 1.0.0
     */
    private function decodeIntegerList(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value   = is_array($decoded) ? $decoded : ($value === '' ? [] : explode(',', $value));
        }

        if (!is_array($value)) {
            $value = [$value];
        }

        $ids = array_values(array_filter(ArrayHelper::toInteger($value)));
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /**
     * Проверяет, что строка похожа на конкретный языковой код Joomla.
     *
     * @param   string  $language  Код языка
     *
     * @return bool
     * @since 1.0.0
     */
    private function isLanguageCode(string $language): bool
    {
        return $language !== '' && $language !== '*';
    }
}
