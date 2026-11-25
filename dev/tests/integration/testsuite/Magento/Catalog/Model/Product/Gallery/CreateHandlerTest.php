<?php
/**
 * Copyright 2015 Adobe
 * All Rights Reserved.
 */
declare(strict_types=1);

namespace Magento\Catalog\Model\Product\Gallery;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\Gallery;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Provides tests for media gallery images creation during product save.
 *
 * @magentoDataFixture Magento/Catalog/_files/product_simple.php
 * @magentoDataFixture Magento/Catalog/_files/product_image.php
 * @magentoDbIsolation enabled
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class CreateHandlerTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var string
     */
    private static $fileName = '/m/a/magento_image.jpg';

    /**
     * @var string
     */
    private $fileLabel = 'Magento image';

    /**
     * @var ObjectManagerInterface
     */
    private $objectManager;

    /**
     * @var CreateHandler
     */
    private $createHandler;

    /**
     * @var Gallery
     */
    private $galleryResource;

    /**
     * @var ProductRepositoryInterface
     */
    private $productRepository;

    /**
     * @var ProductResource
     */
    private $productResource;

    /**
     * @inheritdoc
     */
    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->createHandler = $this->objectManager->create(CreateHandler::class);
        $this->galleryResource = $this->objectManager->create(Gallery::class);
        $this->productRepository = $this->objectManager->create(ProductRepositoryInterface::class);
        $this->productResource = Bootstrap::getObjectManager()->get(ProductResource::class);
    }

    /**
     * Tests gallery processing on product duplication.
     *
     * @covers \Magento\Catalog\Model\Product\Gallery\CreateHandler::execute
     *
     * @return void
     */
    public function testExecuteWithImageDuplicate(): void
    {
        $data = [
            'media_gallery' => ['images' => ['image' => ['file' => self::$fileName, 'label' => $this->fileLabel]]],
            'image' => self::$fileName,
        ];
        $product = $this->initProduct($data);
        $this->createHandler->execute($product);
        $this->assertStringStartsWith('/m/a/magento_image', $product->getData('media_gallery/images/image/new_file'));
        $this->assertEquals($this->fileLabel, $product->getData('image_label'));

        $product->setIsDuplicate(true);
        $product->setData(
            'media_gallery',
            ['images' => ['image' => ['value_id' => '100', 'file' => self::$fileName, 'label' => $this->fileLabel]]]
        );
        $this->createHandler->execute($product);
        $this->assertStringStartsWith('/m/a/magento_image', $product->getData('media_gallery/duplicate/100'));
        $this->assertEquals($this->fileLabel, $product->getData('image_label'));
    }

    /**
     * Check sanity of posted image file name.
     *
     * @param string $imageFileName
     * @return void
     */
    #[DataProvider('illegalFilenameDataProvider')]
    public function testExecuteWithIllegalFilename(string $imageFileName): void
    {
        $this->expectException(\Magento\Framework\Exception\ValidatorException::class);
        $this->expectExceptionMessageMatches('".+ is not a valid file path"');

        $data = [
            'media_gallery' => ['images' => ['image' => ['file' => $imageFileName, 'label' => 'New image']]],
        ];
        $product = $this->initProduct($data);
        $product->setData('image', $imageFileName);
        $this->createHandler->execute($product);
    }

    /**
     * @return array
     */
    public static function illegalFilenameDataProvider(): array
    {
        return [
            ['../../../../../.htaccess'],
            ['/../../../.././.htaccess.tmp'],
        ];
    }

    /**
     * Tests gallery processing with different image roles.
     *
     * @param string $image
     * @param string $smallImage
     * @param string $swatchImage
     * @param string $thumbnail
     * @return void
     */
    #[DataProvider('executeDataProvider')]
    public function testExecuteWithImageRoles(
        string $image,
        string $smallImage,
        string $swatchImage,
        string $thumbnail
    ): void {
        $data = [
            'media_gallery' => ['images' => ['image' => ['file' => self::$fileName, 'label' => '']]],
            'image' => $image,
            'small_image' => $smallImage,
            'swatch_image' => $swatchImage,
            'thumbnail' => $thumbnail,
        ];
        $product = $this->initProduct($data);
        $this->createHandler->execute($product);
        $this->assertMediaImageRoleAttributes($product, $image, $smallImage, $swatchImage, $thumbnail);
    }

    /**
     * Tests gallery processing without images.
     *
     * @param string $image
     * @param string $smallImage
     * @param string $swatchImage
     * @param string $thumbnail
     * @return void
     */
    #[DataProvider('executeDataProvider')]
    public function testExecuteWithoutImages(
        string $image,
        string $smallImage,
        string $swatchImage,
        string $thumbnail
    ): void {
        $data = [
            'media_gallery' => ['images' => ['image' => ['file' => self::$fileName, 'label' => '']]],
            'image' => $image,
            'small_image' => $smallImage,
            'swatch_image' => $swatchImage,
            'thumbnail' => $thumbnail,
        ];
        $product = $this->initProduct($data);
        $this->createHandler->execute($product);
        $product->unsetData('image');
        $product->unsetData('small_image');
        $product->unsetData('swatch_image');
        $product->unsetData('thumbnail');
        $this->createHandler->execute($product);
        $this->assertMediaImageRoleAttributes($product, $image, $smallImage, $swatchImage, $thumbnail);
    }

    /**
     * @return array
     */
    public static function executeDataProvider(): array
    {
        return [
            [
                'image' => self::$fileName,
                'smallImage' => self::$fileName,
                'swatchImage' => self::$fileName,
                'thumbnail' => self::$fileName,
            ],
            [
                'image' => 'no_selection',
                'smallImage' => 'no_selection',
                'swatchImage' => 'no_selection',
                'thumbnail' => 'no_selection',
            ],
        ];
    }

    /**
     * Tests gallery processing with variations of additional gallery image fields.
     *
     * @param string $mediaField
     * @param string $value
     * @param string|null $expectedValue
     * @return void
     */
    #[DataProvider('additionalGalleryFieldsProvider')]
    public function testExecuteWithAdditionalGalleryFields(
        string $mediaField,
        string $value,
        ?string $expectedValue
    ): void {
        $data = [
            'media_gallery' => ['images' => ['image' => ['file' => self::$fileName, $mediaField => $value]]],
        ];
        $product = $this->initProduct($data);
        $this->createHandler->execute($product);
        $galleryAttributeId = $this->productResource->getAttribute('media_gallery')->getAttributeId();
        $productImages = $this->galleryResource->loadProductGalleryByAttributeId($product, $galleryAttributeId);
        $image = reset($productImages);
        $this->assertEquals($image[$mediaField], $expectedValue);
    }

    /**
     * @return array
     */
    public static function additionalGalleryFieldsProvider(): array
    {
        return [
            ['label', '', null],
            ['label', 'Some label', 'Some label'],
            ['disabled', '0', '0'],
            ['disabled', '1', '1'],
            ['position', '1', '1'],
            ['position', '2', '2'],
        ];
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_image_attribute.php
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     * @magentoDataFixture Magento/Catalog/_files/product_image.php
     * @return void
     */
    public function testExecuteWithCustomMediaAttribute(): void
    {
        $data = [
            'media_gallery' => ['images' => ['image' => ['file' => self::$fileName, 'label' => '']]],
            'image' => 'no_selection',
            'small_image' => 'no_selection',
            'swatch_image' => 'no_selection',
            'thumbnail' => 'no_selection',
            'image_attribute' => self::$fileName
        ];
        $product = $this->initProduct($data);
        $this->createHandler->execute($product);
        $mediaAttributeValue = $this->productResource->getAttributeRawValue(
            $product->getId(),
            ['image_attribute'],
            $product->getStoreId()
        );
        $this->assertEquals(self::$fileName, $mediaAttributeValue);
    }

    /**
     * The saved image roles must never keep the temporary upload name, whatever the scope of the role attribute.
     *
     * @magentoDataFixture Magento/Store/_files/second_store.php
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     * @magentoDataFixture Magento/Catalog/_files/product_image.php
     * @param int $smallImageScope
     * @return void
     */
    #[DataProvider('roleAttributeScopeProvider')]
    public function testExecuteReplacesTemporaryRoleValueWhenSavedAtStoreView(int $smallImageScope): void
    {
        $attributeRepository = $this->objectManager->get(ProductAttributeRepositoryInterface::class);
        $smallImage = $attributeRepository->get('small_image');
        $originalScope = (int) $smallImage->getIsGlobal();
        $smallImage->setIsGlobal($smallImageScope);
        $attributeRepository->save($smallImage);
        $this->objectManager->get(EavConfig::class)->clear();
        $this->assertSame(
            $smallImageScope,
            (int) $attributeRepository->get('small_image')->getIsGlobal(),
            'The attribute scope was not changed, the test would not cover what it claims to'
        );

        try {
            $storeId = (int) $this->objectManager->get(StoreManagerInterface::class)
                ->getStore('fixture_second_store')
                ->getId();
            $tmpFile = self::$fileName . '.tmp';
            $product = $this->productRepository->get('simple', true, $storeId, true);
            $product->setData(
                'media_gallery',
                ['images' => [['file' => $tmpFile, 'label' => '', 'position' => 1, 'media_type' => 'image']]]
            );
            foreach (['image', 'small_image', 'thumbnail'] as $role) {
                $product->setData($role, $tmpFile);
            }
            $product->save();

            $linkField = $this->objectManager->get(MetadataPool::class)
                ->getMetadata(ProductInterface::class)
                ->getLinkField();
            $connection = $this->productResource->getConnection();
            $select = $connection->select()
                ->from(['v' => $this->productResource->getTable('catalog_product_entity_varchar')], ['value'])
                ->join(
                    ['a' => $this->productResource->getTable('eav_attribute')],
                    'a.attribute_id = v.attribute_id',
                    []
                )
                ->where('v.' . $linkField . ' = ?', $product->getData($linkField))
                ->where('a.attribute_code = ?', 'small_image');
            $smallImageValues = $connection->fetchCol($select);

            // every row the save wrote, including the other store views of the website for website scope
            $this->assertNotEmpty($smallImageValues);
            foreach ($smallImageValues as $value) {
                $this->assertStringNotContainsString('.tmp', $value);
                $this->assertStringStartsWith('/m/a/magento_image', $value);
            }
            $this->assertStringNotContainsString(
                '.tmp',
                (string) $this->productResource->getAttributeRawValue($product->getId(), 'image', $storeId)
            );
        } finally {
            $smallImage->setIsGlobal($originalScope);
            $attributeRepository->save($smallImage);
            $this->objectManager->get(EavConfig::class)->clear();
        }
    }

    /**
     * @return array
     */
    public static function roleAttributeScopeProvider(): array
    {
        return [
            'store view (core default)' => [ScopedAttributeInterface::SCOPE_STORE],
            'website' => [ScopedAttributeInterface::SCOPE_WEBSITE],
            'global' => [ScopedAttributeInterface::SCOPE_GLOBAL],
        ];
    }

    /**
     * Ensures alt text (label) is persisted for a newly added image on a brand-new product.
     *
     * @return void
     */
    public function testExecutePersistsLabelForNewProductImage(): void
    {
        $label = 'Alt Text Label';

        $mediaConfig = $this->objectManager->get(\Magento\Catalog\Model\Product\Media\Config::class);
        $mediaDirectory = $this->objectManager->get(\Magento\Framework\Filesystem::class)
            ->getDirectoryWrite(\Magento\Framework\App\Filesystem\DirectoryList::MEDIA);
        $mediaDirectory->writeFile($mediaConfig->getMediaPath(self::$fileName), 'existing');

        $product = $this->objectManager->create(Product::class);
        $product->isObjectNew(true);
        $product->setTypeId(Type::TYPE_SIMPLE)
            ->setAttributeSetId(4)
            ->setWebsiteIds([1])
            ->setName('New Alt Product')
            ->setSku('new-alt-product')
            ->setPrice(10)
            ->setVisibility(Visibility::VISIBILITY_BOTH)
            ->setStatus(Status::STATUS_ENABLED)
            ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1])
            ->setImage(self::$fileName)
            ->setSmallImage(self::$fileName)
            ->setThumbnail(self::$fileName)
            ->setData(
                'media_gallery',
                ['images' => [
                    [
                        'file' => self::$fileName,
                        'position' => 1,
                        'label' => $label,
                        'disabled' => 0,
                        'media_type' => 'image',
                    ],
                ]]
            )
            ->setCanSaveCustomOptions(true);
        $product->save();

        $labels = $this->productResource->getAttributeRawValue(
            $product->getId(),
            ['image_label', 'small_image_label', 'thumbnail_label'],
            0
        );
        $this->assertEquals($label, $labels['image_label'] ?? null);
        $this->assertEquals($label, $labels['small_image_label'] ?? null);
        $this->assertEquals($label, $labels['thumbnail_label'] ?? null);
    }

    /**
     * Returns product for testing.
     *
     * @param array $data
     * @return Product
     */
    private function initProduct(array $data): Product
    {
        $product = $this->productRepository->getById(1);
        $product->addData($data);

        return $product;
    }

    /**
     * Asserts product attributes related to gallery images.
     *
     * @param Product $product
     * @param string $image
     * @param string $smallImage
     * @param string $swatchImage
     * @param string $thumbnail
     * @return void
     */
    private function assertMediaImageRoleAttributes(
        Product $product,
        string $image,
        string $smallImage,
        string $swatchImage,
        string $thumbnail
    ): void {
        $productsImageData = $this->productResource->getAttributeRawValue(
            $product->getId(),
            ['image', 'small_image', 'thumbnail', 'swatch_image'],
            $product->getStoreId()
        );
        $this->assertStringStartsWith(
            '/m/a/magento_image',
            $product->getData('media_gallery/images/image/new_file')
        );
        $this->assertEquals($image, $productsImageData['image']);
        $this->assertEquals($smallImage, $productsImageData['small_image']);
        $this->assertEquals($swatchImage, $productsImageData['swatch_image']);
        $this->assertEquals($thumbnail, $productsImageData['thumbnail']);
    }
}
