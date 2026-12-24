<?php

declare(strict_types=1);

namespace Smile\StoreLocator\Test\Unit\Block;

use ArrayIterator;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Template\Context;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Smile\Map\Api\Data\GeoPointInterface;
use Smile\Map\Api\MapInterface;
use Smile\Map\Api\MapProviderInterface;
use Smile\Map\Model\AddressFormatter;
use Smile\Retailer\Api\Data\RetailerExtensionInterface;
use Smile\Retailer\Model\ResourceModel\Retailer\Collection;
use Smile\Retailer\Model\ResourceModel\Retailer\CollectionFactory;
use Smile\Retailer\Model\Retailer;
use Smile\StoreLocator\Api\Data\RetailerAddressInterface;
use Smile\StoreLocator\Block\Search;
use Smile\StoreLocator\Helper\Data;
use Smile\StoreLocator\Helper\Schedule;
use Smile\StoreLocator\Model\Retailer\MarkerDataBuilder;
use Smile\StoreLocator\Model\Retailer\ScheduleManagement;

/**
 * The markers of the store locator search keep their content, their cache entry and their event.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class SearchTest extends TestCase
{
    private CacheInterface&MockObject $cache;
    private EventManagerInterface&MockObject $eventManager;

    /**
     * @inheritdoc
     */
    protected function setUp(): void
    {
        $this->cache = $this->createMock(CacheInterface::class);
        $this->eventManager = $this->createMock(EventManagerInterface::class);
    }

    /**
     * Without a cache entry, the markers are built from the retailers, sent to the observers, then cached.
     */
    public function testMarkersAreBuiltFromTheRetailersAndCached(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->cache->expects($this->once())->method('save')->with(
            $this->isJson(),
            $this->stringStartsWith('smile_storelocator_search_1_'),
            ['smile_store_locator_markers', 'smile_seller'],
            86400
        );
        $this->eventManager->expects($this->once())->method('dispatch')->willReturnCallback(
            function (string $eventName, array $data): void {
                $this->assertSame('smile_store_locator_marker_data', $eventName);
                $data['data_object']->setData('added_by_observer', 'yes');
            }
        );

        $markers = $this->createBlock()->getMarkers();

        $this->assertCount(1, $markers);
        $expected = [
            'id' => 12,
            'latitude' => 48.85,
            'longitude' => 2.35,
            'name' => 'Paris',
            'address' => '1 rue de Rivoli 75001 Paris',
            'url' => 'https://example.com/stores/paris',
            'directionUrl' => 'https://maps.example.com/dir/48.85,2.35',
            'setStoreData' => ['action' => 'https://example.com/storelocator/store/set', 'data' => ['id' => 12]],
            'image' => 'https://example.com/media/seller/paris.jpg',
            'postCode' => '75001',
            'city' => 'Paris',
            'street' => ['1 rue de Rivoli'],
            'url_key' => 'paris',
            'contact_mail' => 'paris@example.com',
            'contact_phone' => '',
            'contact_fax' => '',
            'seller_code' => 'PAR',
            'schedule' => [
                'locale' => 'fr_FR',
                'calendar' => ['2026-12-25' => []],
                'openingHours' => [['start_time' => '09:00', 'end_time' => '19:00']],
                'specialOpeningHours' => [],
            ],
            'added_by_observer' => 'yes',
        ];
        $marker = $markers[0];
        // The order of the keys has no meaning for the JS component.
        ksort($expected);
        ksort($marker);
        $this->assertSame($expected, $marker);
    }

    /**
     * With a cache entry, the retailers are not read and the observers are not called.
     */
    public function testMarkersComeFromTheCache(): void
    {
        $this->cache->method('load')->willReturn('[{"id":12,"name":"Paris"}]');
        $this->cache->expects($this->never())->method('save');
        $this->eventManager->expects($this->never())->method('dispatch');

        $this->assertSame([['id' => 12, 'name' => 'Paris']], $this->createBlock()->getMarkers());
    }

    /**
     * Create the block with one active retailer in the collection.
     */
    private function createBlock(): Search
    {
        $urlBuilder = $this->createStub(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnMap(
            [['storelocator/store/set', ['_secure' => true], 'https://example.com/storelocator/store/set']]
        );
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturnMap(
            [[UrlInterface::URL_TYPE_MEDIA, null, 'https://example.com/media/']]
        );
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $context = $this->createStub(Context::class);
        $context->method('getCache')->willReturn($this->cache);
        $context->method('getEventManager')->willReturn($this->eventManager);
        $context->method('getUrlBuilder')->willReturn($urlBuilder);
        $context->method('getStoreManager')->willReturn($storeManager);

        $map = $this->createStub(MapInterface::class);
        $map->method('getDirectionUrl')->willReturn('https://maps.example.com/dir/48.85,2.35');
        $mapProvider = $this->createStub(MapProviderInterface::class);
        $mapProvider->method('getMap')->willReturn($map);

        $emptyRetailer = $this->createStub(Retailer::class);
        $emptyRetailer->method('getCacheTags')->willReturn(['smile_seller']);
        $collection = $this->createStub(Collection::class);
        $collection->method('getStoreId')->willReturn(1);
        $collection->method('getNewEmptyItem')->willReturn($emptyRetailer);
        $collection->method('getIterator')->willReturn(new ArrayIterator([$this->createRetailer()]));
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $storeLocatorHelper = $this->createStub(Data::class);
        $storeLocatorHelper->method('getRetailerUrl')->willReturn('https://example.com/stores/paris');
        $addressFormatter = $this->createStub(AddressFormatter::class);
        $addressFormatter->method('formatAddress')->willReturn('1 rue de Rivoli 75001 Paris');
        $scheduleHelper = $this->createStub(Schedule::class);
        $scheduleHelper->method('getConfig')->willReturn(['locale' => 'fr_FR']);
        $scheduleManagement = $this->createStub(ScheduleManagement::class);
        $scheduleManagement->method('getCalendar')->willReturn(['2026-12-25' => []]);
        $scheduleManagement->method('getWeekOpeningHours')->willReturn(
            [['start_time' => '09:00', 'end_time' => '19:00']]
        );

        return new Search(
            $context,
            $mapProvider,
            $collectionFactory,
            $storeLocatorHelper,
            $addressFormatter,
            $scheduleHelper,
            $scheduleManagement,
            new Json(),
            ['seller_code'],
            [],
            new MarkerDataBuilder(
                $mapProvider,
                $urlBuilder,
                $storeLocatorHelper,
                $addressFormatter,
                $scheduleHelper,
                $scheduleManagement
            )
        );
    }

    /**
     * Create a retailer located in Paris.
     */
    private function createRetailer(): Retailer&Stub
    {
        $coordinates = $this->createStub(GeoPointInterface::class);
        $coordinates->method('getLatitude')->willReturn(48.85);
        $coordinates->method('getLongitude')->willReturn(2.35);
        $address = $this->createStub(RetailerAddressInterface::class);
        $address->method('getCoordinates')->willReturn($coordinates);
        $address->method('getPostcode')->willReturn('75001');
        $address->method('getCity')->willReturn('Paris');
        $address->method('getStreet')->willReturn(['1 rue de Rivoli']);
        $extensionAttributes = $this->createStub(RetailerExtensionInterface::class);
        $extensionAttributes->method('getAddress')->willReturn($address);
        $extensionAttributes->method('getSpecialOpeningHours')->willReturn([]);

        $retailer = $this->createStub(Retailer::class);
        $retailer->method('getId')->willReturn(12);
        $retailer->method('getName')->willReturn('Paris');
        $retailer->method('getMediaPath')->willReturn('paris.jpg');
        $retailer->method('getExtensionAttributes')->willReturn($extensionAttributes);
        $retailer->method('getData')->willReturnMap(
            [
                ['name', null, 'Paris'],
                ['url_key', null, 'paris'],
                ['contact_mail', null, 'paris@example.com'],
                ['contact_phone', null, null],
                ['contact_fax', null, null],
                ['seller_code', null, 'PAR'],
            ]
        );

        return $retailer;
    }
}
