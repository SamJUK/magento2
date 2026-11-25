<?php
/**
 * Copyright 2026 Adobe
 * All Rights Reserved.
 */
declare(strict_types=1);

namespace Magento\Catalog\Test\Unit\Model\Product\Gallery;

use Magento\Catalog\Api\Data\ProductAttributeInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Gallery\CreateHandler;
use Magento\Catalog\Model\Product\Gallery\DeleteValidator;
use Magento\Catalog\Model\Product\Media\Config;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product\Gallery;
use Magento\Catalog\Model\ResourceModel\Product\MediaGalleryValue;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\ResourceModel\AttributeValue;
use Magento\Framework\EntityManager\EntityMetadataInterface;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Json\Helper\Data;
use Magento\MediaStorage\Helper\File\Storage\Database;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class CreateHandlerTest extends TestCase
{
    private const TMP_FILE = '/x/y/x.jpg.tmp';
    private const NEW_FILE = '/x/y/x.jpg';
    private const ATTRIBUTE_ID = 87;
    private const LABEL_ATTRIBUTE_ID = 88;
    private const LINK_FIELD = 'entity_id';

    /**
     * @var AttributeValue|MockObject
     */
    private $attributeValue;

    /**
     * @var StoreManagerInterface|MockObject
     */
    private $storeManager;

    /**
     * @var Attribute|MockObject
     */
    private $smallImageAttribute;

    /**
     * @var CreateHandler|MockObject
     */
    private $handler;

    /**
     * @var array
     */
    private $productData;

    /**
     * @var array
     */
    private $attributeUpdates = [];

    protected function setUp(): void
    {
        $this->attributeValue = $this->createMock(AttributeValue::class);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);

        $metadata = $this->createMock(EntityMetadataInterface::class);
        $metadata->method('getLinkField')->willReturn(self::LINK_FIELD);
        $metadataPool = $this->createMock(MetadataPool::class);
        $metadataPool->method('getMetadata')->willReturn($metadata);

        $galleryAttribute = $this->createMock(ProductAttributeInterface::class);
        $galleryAttribute->method('getAttributeCode')->willReturn('media_gallery');
        $attributeRepository = $this->createMock(ProductAttributeRepositoryInterface::class);
        $attributeRepository->method('get')->willReturn($galleryAttribute);

        $this->smallImageAttribute = $this->createMock(Attribute::class);
        $this->smallImageAttribute->method('getAttributeId')->willReturn((string) self::ATTRIBUTE_ID);
        $labelAttribute = $this->createMock(Attribute::class);
        $labelAttribute->method('getAttributeId')->willReturn((string) self::LABEL_ATTRIBUTE_ID);
        $eavConfig = $this->createMock(EavConfig::class);
        $eavConfig->method('getEntityAttributes')->willReturn([
            'small_image' => $this->smallImageAttribute,
            'small_image_label' => $labelAttribute
        ]);

        $mediaConfig = $this->createMock(Config::class);
        $mediaConfig->method('getMediaAttributeCodes')->willReturn(['small_image']);

        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($this->createMock(WriteInterface::class));

        $this->handler = $this->getMockBuilder(CreateHandler::class)
            ->setConstructorArgs([
                $metadataPool,
                $attributeRepository,
                $this->createMock(Gallery::class),
                $this->createMock(Data::class),
                $mediaConfig,
                $filesystem,
                $this->createMock(Database::class),
                $this->storeManager,
                $this->createMock(DeleteValidator::class),
                $this->createMock(MediaGalleryValue::class),
                $this->attributeValue,
                $eavConfig
            ])
            ->onlyMethods(['moveImageFromTmp', 'processNewAndExistingImages'])
            ->getMock();
        $this->handler->method('moveImageFromTmp')->willReturn(self::NEW_FILE);
    }

    /**
     * The entity save runs before this handler and has already written the posted (temporary) role value,
     * so the rows below hold the temporary file name.
     *
     * @return array
     */
    public static function roleValueDataProvider(): array
    {
        return [
            'global attribute edited at store view: row lives at the default store' => [
                'isGlobal' => true,
                'storeId' => 1,
                'storeRows' => [self::storeRow(0)],
                'expectedUpdateStoreId' => 0
            ],
            'store view attribute with store row' => [
                'isGlobal' => false,
                'storeId' => 1,
                'storeRows' => [self::storeRow(1)],
                'expectedUpdateStoreId' => 1
            ],
            'store view attribute without store row keeps inheriting' => [
                'isGlobal' => false,
                'storeId' => 1,
                'storeRows' => [self::storeRow(0)],
                'expectedUpdateStoreId' => null
            ],
            'default scope' => [
                'isGlobal' => false,
                'storeId' => 0,
                'storeRows' => [self::storeRow(0)],
                'expectedUpdateStoreId' => 0
            ],
        ];
    }

    private static function storeRow(int $storeId): array
    {
        return ['attribute_id' => (string) self::ATTRIBUTE_ID, 'store_id' => $storeId, 'value' => self::TMP_FILE];
    }

    #[DataProvider('roleValueDataProvider')]
    public function testTemporaryRoleValueIsReplacedInTheScopeItWasSavedTo(
        bool $isGlobal,
        int $storeId,
        array $storeRows,
        ?int $expectedUpdateStoreId
    ): void {
        $this->smallImageAttribute->method('isScopeGlobal')->willReturn($isGlobal);
        $this->storeManager->method('hasSingleStore')->willReturn(false);
        $this->attributeValue->method('getValues')->willReturn($storeRows);

        $product = $this->createProduct($storeId, ['small_image' => self::TMP_FILE]);

        $this->handler->execute($product);

        $expected = $expectedUpdateStoreId === null ? [] : [['small_image', self::NEW_FILE, $expectedUpdateStoreId]];
        $this->assertSame($expected, $this->attributeUpdates);
    }

    public function testTemporaryRoleValueIsReplacedInEveryStoreViewOfTheWebsite(): void
    {
        $this->smallImageAttribute->method('isScopeGlobal')->willReturn(false);
        $this->smallImageAttribute->method('isScopeWebsite')->willReturn(true);
        $website = $this->createMock(Website::class);
        $website->method('getStoreIds')->willReturn(['1' => '1', '2' => '2', '4' => '4', '6' => '6', '7' => '7']);
        $store = $this->createMock(Store::class);
        $store->method('getWebsite')->willReturn($website);
        $this->storeManager->method('getStore')->with(2)->willReturn($store);
        $this->storeManager->method('hasSingleStore')->willReturn(false);
        $this->attributeValue->method('getValues')->willReturn([
            self::storeRow(0),
            self::storeRow(1),
            self::storeRow(2),
            self::storeRow(4),
            ['attribute_id' => (string) self::ATTRIBUTE_ID, 'store_id' => 6, 'value' => '/o/t/own-value.jpg'],
            ['attribute_id' => (string) self::ATTRIBUTE_ID, 'store_id' => 5, 'value' => '/o/t/other-website.jpg']
        ]);

        $product = $this->createProduct(2, ['small_image' => self::TMP_FILE]);

        $this->handler->execute($product);

        // Store 6 keeps its own value, store 7 has no row (an update there would create one for the whole website)
        $this->assertSame(
            [
                ['small_image', self::NEW_FILE, 2],
                ['small_image', self::NEW_FILE, 1],
                ['small_image', self::NEW_FILE, 4],
            ],
            $this->attributeUpdates
        );
    }

    public function testRemovedImageHoldingGlobalRoleIsClearedAtDefaultStore(): void
    {
        $this->smallImageAttribute->method('isScopeGlobal')->willReturn(true);
        $this->storeManager->method('hasSingleStore')->willReturn(false);
        $this->attributeValue->method('getValues')->willReturn([
            ['attribute_id' => (string) self::ATTRIBUTE_ID, 'store_id' => 0, 'value' => '/o/l/old.jpg']
        ]);

        $product = $this->createProduct(
            1,
            ['small_image' => '/o/l/old.jpg'],
            [['file' => '/o/l/old.jpg', 'value_id' => 9, 'removed' => 1]]
        );

        $this->handler->execute($product);

        $this->assertSame([['small_image', 'no_selection', 0]], $this->attributeUpdates);
    }

    public function testUnrelatedRoleValueIsLeftAlone(): void
    {
        $this->smallImageAttribute->method('isScopeGlobal')->willReturn(false);
        $this->storeManager->method('hasSingleStore')->willReturn(false);
        $this->attributeValue->method('getValues')->willReturn([]);

        $product = $this->createProduct(1, ['small_image' => '/o/l/inherited.jpg']);

        $this->handler->execute($product);

        $this->assertSame('/o/l/inherited.jpg', $this->productData['small_image']);
        $this->assertSame([], $this->attributeUpdates);
    }

    /**
     * @param int $storeId
     * @param array $roles
     * @return Product|MockObject
     */
    private function createProduct(int $storeId, array $roles, ?array $images = null): Product
    {
        $this->productData = $roles + [
            self::LINK_FIELD => 5,
            'media_gallery' => [
                'images' => $images ?? [
                    ['file' => self::TMP_FILE, 'label' => 'Front', 'position' => 1]
                ]
            ]
        ];
        $this->attributeUpdates = [];

        $product = $this->createMock(Product::class);
        $product->method('getData')->willReturnCallback(
            fn ($key = null) => $key === null ? $this->productData : ($this->productData[$key] ?? null)
        );
        $product->method('hasData')->willReturnCallback(fn ($key) => array_key_exists($key, $this->productData));
        $product->method('setData')->willReturnCallback(
            function ($key, $value = null) use ($product) {
                $this->productData[$key] = $value;
                return $product;
            }
        );
        $product->method('getOrigData')->willReturn(null);
        $product->method('dataHasChangedFor')->willReturn(true);
        $product->method('getStoreId')->willReturn($storeId);
        $product->method('isObjectNew')->willReturn(false);
        $product->method('isLockedAttribute')->willReturn(false);
        $product->method('addAttributeUpdate')->willReturnCallback(
            function ($code, $value, $store) use ($product) {
                if ($code !== 'small_image') {
                    return $product;
                }
                $this->attributeUpdates[] = [$code, $value, $store];
                return $product;
            }
        );

        return $product;
    }
}
