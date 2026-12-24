<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\ListsBackend\Models\Item;
use ClarionApp\ListsBackend\Models\ItemList;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UuidShape;
use Tests\TestCase;

/**
 * The ids the package draws are random version 4 ids on every framework
 * line: lists and items created without an id (the bridge's creating hook)
 * and the items of a clone (ListCopier). Neither model uses HasUuids, whose
 * generator changes between lines.
 *
 * Each id is classified by its own bits only: version nibble 4, the RFC 4122
 * variant, and no time prefix (the first 48 bits are neither a COMB time nor
 * a version 7 time within a day of now). A random id falls in that window
 * by chance about once in 16 000, so over the thousand ids drawn here at
 * most two may; every ordered (COMB) id falls in it.
 */
class PackageDrawnIdsTest extends TestCase
{
    private const ITEMS = 500;

    /** Ids allowed to read as time-prefixed by chance, per kind. */
    private const CHANCE_ALLOWANCE = 2;

    #[Test]
    public function neither_model_uses_has_uuids(): void
    {
        foreach ([ItemList::class, Item::class] as $model) {
            $this->assertNotContains(HasUuids::class, class_uses_recursive($model), "{$model} draws no id through HasUuids");
        }
    }

    #[Test]
    public function created_and_cloned_ids_are_random_version_4_ids(): void
    {
        $this->signIn();

        $items = [];
        for ($i = 1; $i <= self::ITEMS; $i++) {
            $items[] = ['name' => "Item {$i}"];
        }
        $created = $this->postJson($this->api('/lists'), ['name' => 'Many', 'items' => $items])->assertStatus(201);
        $clone = $this->postJson($this->api('/lists/'.$created->json('id').'/clone'))->assertStatus(201);

        $bridged = array_merge([(string) $created->json('id'), (string) $clone->json('id')], array_map('strval', array_column($created->json('items'), 'id')));
        $cloned = array_map('strval', array_column($clone->json('items'), 'id'));
        $this->assertCount(self::ITEMS + 2, $bridged, 'premise: every list and item created was answered');
        $this->assertCount(self::ITEMS, $cloned, 'premise: every item was cloned');

        $now = time();
        foreach (['created without an id' => $bridged, 'cloned' => $cloned] as $kind => $ids) {
            $timePrefixed = 0;
            foreach ($ids as $id) {
                $this->assertTrue(UuidShape::isUuid($id), "{$kind}: {$id} is a UUID");
                $this->assertSame(4, UuidShape::versionNibble($id), "{$kind}: {$id} is a version 4 id");
                $this->assertTrue(UuidShape::hasRfc4122Variant($id), "{$kind}: {$id} has the RFC 4122 variant");
                $this->assertFalse(UuidShape::isV7($id), "{$kind}: {$id} is not a version 7 id");
                if (! UuidShape::hasNoTimePrefix($id, $now)) {
                    $timePrefixed++;
                }
            }
            $this->assertLessThanOrEqual(self::CHANCE_ALLOWANCE, $timePrefixed, "{$kind}: ids whose first 48 bits read as a time within a day of now");
        }

        $all = array_merge($bridged, $cloned);
        $this->assertGreaterThanOrEqual(1000, count($all), 'premise: a thousand draws');
        $this->assertSame(count($all), count(array_unique($all)), 'every id drawn is distinct');

        // The clone's new ids follow the source order by byte order, so
        // items tied on position keep their order.
        $sorted = $cloned;
        usort($sorted, 'strcmp');
        $this->assertSame($sorted, $cloned, 'the clone\'s ids increase by byte order along the list order');
        $this->assertSame(array_column($created->json('items'), 'name'), array_column($clone->json('items'), 'name'), 'premise: the clone is in the source order');
    }
}
