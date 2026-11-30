<?php

declare(strict_types=1);

namespace App\Tests\Integration\Search;

use App\Dto\Product\Search;
use App\Entity\Address;
use App\Entity\Product;
use App\Entity\User;
use App\Search\Meilisearch;
use App\Test\ContainerRepositoryTrait;
use App\Tests\TestReference;
use Meilisearch\Exceptions\ApiException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MeilisearchTest extends KernelTestCase
{
    use ContainerRepositoryTrait;

    public function testIndexProducts(): void
    {
        /** @var Meilisearch $meilisearch */
        $meilisearch = self::getContainer()->get(Meilisearch::class);
        $object = $this->getProductRepository()->get(TestReference::OBJECT_LOIC_1);
        $service = $this->getProductRepository()->get(TestReference::SERVICE_LOIC_1);
        $meilisearch->indexProducts([$object, $service]);
        $searchDto = new Search('vélo');
        $results = $meilisearch->search($searchDto);
        self::assertNotEmpty($results);
    }

    public function testWaitForTasksThrowsOnFailedTask(): void
    {
        /** @var Meilisearch $meilisearch */
        $meilisearch = self::getContainer()->get(Meilisearch::class);
        // a task on a missing index fails when it is processed, not when it is created
        $task = $meilisearch->getClient()->index('missing_index')->deleteAllDocuments();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Meilisearch task \d+ \(documentDeletion\) failed with status "failed"/');
        $meilisearch->waitForTasks([$task['taskUid']]);
    }

    public function testSyncProducts(): void
    {
        /** @var Meilisearch $meilisearch */
        $meilisearch = self::getContainer()->get(Meilisearch::class);
        $product = $this->getProductRepository()->get(TestReference::OBJECT_LOIC_1);
        $id = (string) $product->getId();

        $meilisearch->waitForTasks($meilisearch->syncProducts([], [$product]));
        self::assertFalse($this->isInIndex($meilisearch, $id));

        $meilisearch->waitForTasks($meilisearch->syncProducts([$product], []));
        self::assertTrue($this->isInIndex($meilisearch, $id));
    }

    public function testAssertDocumentCountThrowsOnMismatch(): void
    {
        /** @var Meilisearch $meilisearch */
        $meilisearch = self::getContainer()->get(Meilisearch::class);
        $index = $meilisearch->getIndex();
        $count = $index->stats()['numberOfDocuments'];
        $meilisearch->assertDocumentCount($index, $count);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('The "products" index contains %d document(s) instead of %d.', $count, $count + 1));
        $meilisearch->assertDocumentCount($index, $count + 1);
    }

    /**
     * The distance to the product of a user is computed from the blurred location
     * of its owner, not from the exact address.
     */
    public function testProximitySearchDistanceUsesTheBlurredOwnerLocation(): void
    {
        /** @var Meilisearch $meilisearch */
        $meilisearch = self::getContainer()->get(Meilisearch::class);
        $owner = $this->getUserRepository()->get(TestReference::ADMIN_LOIC);
        $product = $this->getProductRepository()->get(TestReference::OBJECT_LOIC_1);

        $index = $meilisearch->getIndex();
        $task = $index->addDocuments([$meilisearch->normalizeProduct($product)], Meilisearch::PRIMARY_KEY);
        $index->waitForTask($task['taskUid']);

        // reference point chosen by the visitor (Lille)
        $city = (new Address())
            ->setLocality('Lille')
            ->setLatitude('50.6365654')
            ->setLongitude('3.0635282');

        $distance = $this->getDistance($meilisearch, $city, $owner, (string) $product->getId());

        // distance to the grid node (50.62, 3.08), not to the address (50.6241657, 3.0809541)
        self::assertEqualsWithDelta(self::haversine(50.6365654, 3.0635282, 50.62, 3.08), $distance, 0.01);
        self::assertGreaterThan(0.1, abs($distance - self::haversine(50.6365654, 3.0635282, 50.6241657, 3.0809541)));
    }

    private function isInIndex(Meilisearch $meilisearch, string $id): bool
    {
        try {
            $meilisearch->getIndex()->getDocument($id);
        } catch (ApiException $e) {
            self::assertSame(404, $e->httpStatus);

            return false;
        }

        return true;
    }

    private function getDistance(Meilisearch $meilisearch, Address $city, User $owner, string $productId): float
    {
        $searchDto = new Search('');
        $searchDto->city = $city;
        $searchDto->distance = 20;
        $searchDto->place = $owner;
        $products = $meilisearch->search($searchDto)->getHits();
        foreach ($products as $product) {
            self::assertInstanceOf(Product::class, $product);
            if ((string) $product->getId() === $productId) {
                self::assertNotNull($product->getGeoDistance());

                return $product->getGeoDistance();
            }
        }

        self::fail('Product not found in the proximity search.');
    }

    /**
     * Distance in km between two points.
     */
    private static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371.0 * 2 * asin(sqrt($a));
    }
}
