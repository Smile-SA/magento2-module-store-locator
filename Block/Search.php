<?php

declare(strict_types=1);

namespace Smile\StoreLocator\Block;

use DateTime;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\DataObject;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Profiler;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Store\Model\Store;
use Magento\Theme\Block\Html\Breadcrumbs;
use Smile\Map\Api\MapInterface;
use Smile\Map\Api\MapProviderInterface;
use Smile\Map\Model\AddressFormatter;
use Smile\Retailer\Api\Data\RetailerExtensionInterface;
use Smile\Retailer\Api\Data\RetailerInterface;
use Smile\Retailer\Model\ResourceModel\Retailer\Collection;
use Smile\Retailer\Model\ResourceModel\Retailer\CollectionFactory as RetailerCollectionFactory;
use Smile\StoreLocator\Helper\Data;
use Smile\StoreLocator\Helper\Schedule;
use Smile\StoreLocator\Model\Retailer\MarkerDataBuilder;
use Smile\StoreLocator\Model\Retailer\ScheduleManagement;

/**
 * Shop search block.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class Search extends Template implements IdentityInterface
{
    private const DEFAULT_ATTRIBUTES_TO_SELECT = ['name', 'url_key', 'contact_mail', 'contact_phone', 'contact_fax'];
    public const CACHE_TAG = 'smile_store_locator_markers';

    private MapInterface $map;
    private CacheInterface $cacheInterface;
    private array $attributesToSelect;
    private MarkerDataBuilder $markerDataBuilder;

    /**
     * The address formatter, the schedule helper and the schedule management are not used anymore (see
     * MarkerDataBuilder): they keep their place for the classes that extend this block.
     *
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     * @phpstan-ignore constructor.unusedParameter, constructor.unusedParameter, constructor.unusedParameter
     */
    public function __construct(
        Context $context,
        MapProviderInterface $mapProvider,
        private RetailerCollectionFactory $retailerCollectionFactory,
        private Data $storeLocatorHelper,
        AddressFormatter $addressFormatter,
        Schedule $scheduleHelper,
        ScheduleManagement $scheduleManagement,
        private SerializerInterface $serializer,
        array $additionalAttributesToSelect = [],
        array $data = [],
        ?MarkerDataBuilder $markerDataBuilder = null
    ) {
        parent::__construct($context, $data);
        $this->markerDataBuilder = $markerDataBuilder ?? ObjectManager::getInstance()->get(MarkerDataBuilder::class);
        $this->map = $mapProvider->getMap();
        $this->cacheInterface = $context->getCache();
        $this->attributesToSelect = array_values(
            array_merge(self::DEFAULT_ATTRIBUTES_TO_SELECT, $additionalAttributesToSelect)
        );

        $this->addData(
            [
                'cache_lifetime' => false,
                'cache_tags'     => $this->getIdentities(),
            ]
        );
    }

    /**
     * @inheritdoc
     */
    public function getJsLayout()
    {
        $jsLayout = $this->jsLayout;

        $jsLayout['components']['store-locator-search']['provider'] = $this->map->getIdentifier();
        $jsLayout['components']['store-locator-search']['markers']  = $this->getMarkers();
        $jsLayout['components']['store-locator-search'] = array_merge(
            $jsLayout['components']['store-locator-search'],
            $this->map->getConfig()
        );

        $jsLayout['components']['store-locator-search']['children']['geocoder']['provider'] = $this->map
            ->getIdentifier();
        $jsLayout['components']['store-locator-search']['children']['geocoder'] = array_merge(
            $jsLayout['components']['store-locator-search']['children']['geocoder'],
            $this->map->getConfig()
        );

        $placeholder = $this->storeLocatorHelper->getSearchPlaceholder();
        $jsLayout['components']['store-locator-search']['searchPlaceholderText'] = $placeholder;
        $jsLayout['components']['store-locator-search']['children']['geocoder']['searchPlaceholderText'] = $placeholder;

        if ($this->getRequest()->getParam('query', false)) {
            $query = $this->getRequest()->getParam('query', false);
            $jsLayout['components']['store-locator-search']['children']['geocoder']['fulltextSearch'] =
                $this->escapeJsQuote($query);
        }

        return $this->serializer->serialize($jsLayout);
    }

    /**
     * List of markers displayed on the map.
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    public function getMarkers(): array
    {
        $collection = $this->getRetailerCollection();
        $todayDate = (new DateTime())->format('Y-m-d');
        $cacheKey = sprintf('%s_%s_%s', 'smile_storelocator_search', $collection->getStoreId(), $todayDate);
        $markers = $this->cacheInterface->load($cacheKey);
        $attributes = $this->attributesToSelect;
        unset($attributes['name'], $attributes['url_key']);

        if (!$markers) {
            Profiler::start('SmileStoreLocator:STORES');
            $imageUrlRetailer = $this->getImageUrl() . 'seller/';
            $markers = [];
            /** @var RetailerInterface $retailer */
            foreach ($collection as $retailer) {
                /** @var RetailerExtensionInterface $retailerExtensionAttr */
                $retailerExtensionAttr = $retailer->getExtensionAttributes();
                $markerData = $this->markerDataBuilder->build($retailer);
                $markerData['image'] = $retailer->getMediaPath()
                    ? $imageUrlRetailer . $retailer->getMediaPath()
                    : false;
                $markerData['street'] = $retailerExtensionAttr->getAddress()->getStreet();
                foreach ($attributes as $contactAttribute) {
                    $markerData[$contactAttribute] = $retailer->getData($contactAttribute)
                        ? $retailer->getData($contactAttribute)
                        : '';
                }
                $marketDataObject = new DataObject($markerData);
                $this->_eventManager->dispatch('smile_store_locator_marker_data', ['data_object' => $marketDataObject]);
                $markers[] = $marketDataObject->getData();
            }
            Profiler::stop('SmileStoreLocator:STORES');

            $markers = $this->serializer->serialize($markers);
            $this->cacheInterface->save(
                $markers,
                $cacheKey,
                $this->getIdentities(),
                86400
            );
        }

        return $this->serializer->unserialize($markers);
    }

    /**
     * @inheritdoc
     */
    public function getIdentities(): array
    {
        return array_merge([self::CACHE_TAG], $this->getRetailerCollection()->getNewEmptyItem()->getCacheTags() ?? []);
    }

    /**
     * @inheritdoc
     */
    protected function _prepareLayout(): self
    {
        parent::_prepareLayout();

        /** @var Breadcrumbs|bool $breadcrumbsBlock */
        $breadcrumbsBlock = $this->getLayout()->getBlock('breadcrumbs');
        if ($breadcrumbsBlock) {
            $siteHomeUrl = $this->getBaseUrl();
            $breadcrumbsBlock->addCrumb(
                'home',
                ['label' => __('Home'), 'title' => __('Go to Home Page'), 'link' => $siteHomeUrl]
            );
            $breadcrumbsBlock->addCrumb(
                'search',
                ['label' => __('Our stores'), 'title' => __('Our stores')]
            );
        }

        $this->pageConfig->getTitle()->set(__('Shop Search'));

        return $this;
    }

    /**
     * Collection of displayed retailers.
     *
     * @throws LocalizedException
     */
    private function getRetailerCollection(): Collection
    {
        $retailerCollection = $this->retailerCollectionFactory->create();
        $retailerCollection->addAttributeToSelect($this->attributesToSelect);
        $retailerCollection->addFieldToFilter('is_active', 1);
        $retailerCollection->addOrder('name', 'asc');

        return $retailerCollection;
    }

    /**
     * Get base media url.
     *
     * @throws NoSuchEntityException
     */
    public function getImageUrl(): string
    {
        /** @var Store $currentStore */
        $currentStore = $this->_storeManager->getStore();

        return $currentStore->getBaseUrl(UrlInterface::URL_TYPE_MEDIA);
    }
}
