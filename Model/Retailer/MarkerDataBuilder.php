<?php

declare(strict_types=1);

namespace Smile\StoreLocator\Model\Retailer;

use Magento\Framework\Profiler;
use Magento\Framework\UrlInterface;
use Smile\Map\Api\MapInterface;
use Smile\Map\Api\MapProviderInterface;
use Smile\Map\Model\AddressFormatter;
use Smile\Retailer\Api\Data\RetailerExtensionInterface;
use Smile\Retailer\Api\Data\RetailerInterface;
use Smile\StoreLocator\Helper\Data;
use Smile\StoreLocator\Helper\Schedule;

/**
 * Build the data of a store displayed on a map or in a list of stores.
 *
 * Shared by the lists of stores (store locator search and the modules built on it), which add their own fields.
 */
class MarkerDataBuilder
{
    private MapInterface $map;

    public function __construct(
        MapProviderInterface $mapProvider,
        private UrlInterface $urlBuilder,
        private Data $storeLocatorHelper,
        private AddressFormatter $addressFormatter,
        private Schedule $scheduleHelper,
        private ScheduleManagement $scheduleManagement
    ) {
        $this->map = $mapProvider->getMap();
    }

    /**
     * Get the identity, the location, the links and the schedule of a store.
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    public function build(RetailerInterface $retailer): array
    {
        /** @var RetailerExtensionInterface $extensionAttributes */
        $extensionAttributes = $retailer->getExtensionAttributes();
        $address = $extensionAttributes->getAddress();
        $coordinates = $address->getCoordinates();

        Profiler::start('SmileStoreLocator:STORES_DATA');
        $markerData = [
            'id' => $retailer->getId(),
            'latitude' => $coordinates->getLatitude(),
            'longitude' => $coordinates->getLongitude(),
            'name' => $retailer->getName(),
            'address' => $this->addressFormatter->formatAddress($address, AddressFormatter::FORMAT_ONELINE),
            'url' => $this->storeLocatorHelper->getRetailerUrl($retailer),
            'directionUrl' => $this->map->getDirectionUrl($coordinates),
            'setStoreData' => [
                'action' => $this->urlBuilder->getUrl('storelocator/store/set', ['_secure' => true]),
                'data' => ['id' => $retailer->getId()],
            ],
            'postCode' => $address->getPostcode(),
            'city' => $address->getCity(),
            'street' => $address->getStreet(),
        ];
        Profiler::stop('SmileStoreLocator:STORES_DATA');

        Profiler::start('SmileStoreLocator:STORES_SCHEDULE');
        $markerData['schedule'] = array_merge(
            $this->scheduleHelper->getConfig(),
            [
                'calendar' => $this->scheduleManagement->getCalendar($retailer),
                'openingHours' => $this->scheduleManagement->getWeekOpeningHours($retailer),
                'specialOpeningHours' => $extensionAttributes->getSpecialOpeningHours(),
            ]
        );
        Profiler::stop('SmileStoreLocator:STORES_SCHEDULE');

        return $markerData;
    }
}
