<?php

namespace Tests\Feature\Tenancy;

use App\Models\CashShift;
use App\Models\Category;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

/**
 * The item lookup of the cashier screen: what a typed or scanned term finds, with its units, prices and the stock
 * of the warehouse of the cashier's own open shift.
 */
class CashierProductLookupTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_cashier_lookup';

    private Store $store;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_cashier_lookup']);
        $this->cashier = $this->storeUser();
        $this->openShiftFor($this->cashier);
    }

    private function lookup(string $term, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->cashier)->getJson(route('tenant.cashier.products', ['tenant' => $this->store->code, 'q' => $term]));
    }

    public function test_a_typed_term_finds_the_item_with_its_units_prices_and_stock(): void
    {
        $this->sellableProduct('Kuas Cat', '40');

        $this->lookup('kuas')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Kuas Cat')
            ->assertJsonPath('data.0.base_unit', 'PCS')
            ->assertJsonPath('data.0.stock', '40.000')
            ->assertJsonPath('data.0.units.0.code', 'PCS')
            ->assertJsonPath('data.0.units.0.price', '10000.00')
            ->assertJsonPath('data.0.units.1.code', 'DUS')
            ->assertJsonPath('data.0.units.1.conversion_factor', '12.000');
    }

    public function test_a_blank_term_finds_nothing(): void
    {
        $this->sellableProduct('Kuas');

        $this->lookup('   ')->assertOk()->assertExactJson(['data' => [], 'has_more' => false]);
    }

    private function lookupPage(string $term, int $page): TestResponse
    {
        return $this->actingAs($this->cashier)->getJson(route('tenant.cashier.products', ['tenant' => $this->store->code, 'q' => $term, 'page' => $page]));
    }

    private function priceItAt(Product $product, string $price): void
    {
        $this->store->run(fn () => $product->productUnits()->where('is_base', true)->update(['selling_price' => $price]));
    }

    public function test_every_word_typed_must_be_found_in_any_order(): void
    {
        $profile = $this->sellableProduct('Profil Hollow 350 Galvalum');
        $this->sellableProduct('Profil Hollow 200');
        $this->sellableProduct('Pipa 350');

        $this->lookup('350 profil')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $profile->id);
    }

    public function test_a_word_may_be_found_in_the_sku_instead_of_the_name(): void
    {
        $product = $this->sellableProduct('Profil Hollow', '10', ['sku' => 'MB0350']);
        $this->sellableProduct('Profil Siku', '10', ['sku' => 'MB0100']);

        $this->lookup('profil 0350')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $product->id);
    }

    public function test_an_exact_sku_comes_first_then_the_names_that_begin_with_the_term_by_name(): void
    {
        $contains = $this->sellableProduct('Besi Profil 350', '10');
        $startsWith = $this->sellableProduct('Profil 350 Cheap', '10');
        $startsWithDearer = $this->sellableProduct('Profil 350 Dear', '10');
        $soldOut = $this->sellableProduct('Profil 350 Soldout', '0');
        $exactSku = $this->sellableProduct('Zzz Last By Name', '0', ['sku' => 'profil']);

        $this->priceItAt($contains, '900000');
        $this->priceItAt($startsWith, '50000');
        $this->priceItAt($startsWithDearer, '80000');
        $this->priceItAt($soldOut, '99000');

        $found = array_column($this->lookup('profil')->assertOk()->json('data'), 'id');

        $this->assertSame([$exactSku->id, $startsWith->id, $startsWithDearer->id, $soldOut->id, $contains->id], $found);
    }

    /** @return list<int> the ids found, in the order they came */
    private function lookupSorted(string $term, string $sort): array
    {
        $response = $this->actingAs($this->cashier)->getJson(route('tenant.cashier.products', ['tenant' => $this->store->code, 'q' => $term, 'sort' => $sort]));

        return array_column($response->assertOk()->json('data'), 'id');
    }

    /** @return array{0: Product, 1: Product, 2: Product} three items of the same family: [Bata 1, Bata 2 (cheap), Bata 3] by name, priced 30000, 10000 and 20000 */
    private function threeBricks(): array
    {
        $first = $this->sellableProduct('Bata 1');
        $second = $this->sellableProduct('Bata 2');
        $third = $this->sellableProduct('Bata 3');

        $this->priceItAt($first, '30000');
        $this->priceItAt($second, '10000');
        $this->priceItAt($third, '20000');

        return [$first, $second, $third];
    }

    public function test_the_cashier_can_sort_the_results_by_name_descending(): void
    {
        [$first, $second, $third] = $this->threeBricks();

        $this->assertSame([$third->id, $second->id, $first->id], $this->lookupSorted('bata', 'name:desc'));
    }

    public function test_the_cashier_can_sort_the_results_by_price_ascending(): void
    {
        [$first, $second, $third] = $this->threeBricks();

        $this->assertSame([$second->id, $third->id, $first->id], $this->lookupSorted('bata', 'price:asc'));
    }

    public function test_the_first_sort_chosen_weighs_most_and_the_next_breaks_its_ties(): void
    {
        $cheapB = $this->sellableProduct('Bata B');
        $cheapA = $this->sellableProduct('Bata A');
        $dear = $this->sellableProduct('Bata C');

        $this->priceItAt($cheapB, '10000');
        $this->priceItAt($cheapA, '10000');
        $this->priceItAt($dear, '50000');

        $this->assertSame([$cheapA->id, $cheapB->id, $dear->id], $this->lookupSorted('bata', 'price:asc,name:asc'));
        $this->assertSame([$dear->id, $cheapB->id, $cheapA->id], $this->lookupSorted('bata', 'price:desc,name:desc'));
    }

    public function test_a_sort_that_is_not_understood_is_ignored_and_the_default_order_stays(): void
    {
        [$first, $second, $third] = $this->threeBricks();

        $this->assertSame([$first->id, $second->id, $third->id], $this->lookupSorted('bata', 'stock:asc,name:sideways,;drop table'));
    }

    public function test_an_exact_sku_stays_first_whatever_the_cashier_sorted_by(): void
    {
        [$first] = $this->threeBricks();
        $exactSku = $this->sellableProduct('Zzz Paling Murah', '0', ['sku' => 'bata']);
        $this->priceItAt($exactSku, '1');

        $found = $this->lookupSorted('bata', 'price:desc');

        $this->assertSame($exactSku->id, $found[0]);
        $this->assertSame($first->id, $found[1]);
    }

    public function test_a_name_with_the_whole_phrase_comes_before_one_with_the_words_apart_until_the_cashier_sorts(): void
    {
        $apart = $this->sellableProduct('Abu Pipa PVC Tipis 1');
        $together = $this->sellableProduct('Zeta Pipa PVC 1 Abu');
        $this->sellableProduct('Kran Air');

        $this->priceItAt($apart, '90000');
        $this->priceItAt($together, '10000');

        $this->assertSame([$together->id, $apart->id], array_column($this->lookup('pvc 1')->assertOk()->json('data'), 'id'));
        $this->assertSame([$apart->id, $together->id], $this->lookupSorted('pvc 1', 'name:asc'));
        $this->assertSame([$apart->id, $together->id], $this->lookupSorted('pvc 1', 'price:desc'));
    }

    public function test_the_inch_mark_in_a_term_is_ignored(): void
    {
        $pipe = $this->sellableProduct('Pipa pvc 1 C Abu abu');
        $this->sellableProduct('Pipa pvc 3 C Abu abu');

        foreach (['pvc 1"', 'pvc 1″', 'pvc 1”', '"pvc" 1'] as $term) {
            $this->assertContains($pipe->id, array_column($this->lookup($term)->assertOk()->json('data'), 'id'), $term);
        }

        $this->lookup('"')->assertOk()->assertExactJson(['data' => [], 'has_more' => false]);
    }

    public function test_the_foot_mark_in_a_term_is_ignored_like_the_inch_mark(): void
    {
        $wrench = $this->sellableProduct('Kunci Pipa 10 Lippro', '100', ['sku' => 'KUNCI-A']);
        $this->sellableProduct('Kunci Pipa 12 Lippro', '100', ['sku' => 'KUNCI-B']);

        foreach (["pipa 10'", 'pipa 10’', "'pipa' 10"] as $term) {
            $this->assertSame([$wrench->id], array_column($this->lookup($term)->assertOk()->json('data'), 'id'), $term);
        }
    }

    public function test_a_size_is_found_however_the_name_writes_it(): void
    {
        $spaced = $this->sellableProduct('Klem Pipa Plat 1 1/2 Besi');
        $runTogether = $this->sellableProduct('Klem Pipa Plat 11/2" Besi');
        $hyphened = $this->sellableProduct('Klem Pipa Plat 1-1/2 Besi');
        $this->sellableProduct('Klem Pipa Plat 1/2 Besi');
        $this->sellableProduct('Klem Pipa Plat 2 Besi');
        $commaDecimal = $this->sellableProduct('Pipa Besi Hitam 1,5X2X6');
        $pointDecimal = $this->sellableProduct('Pipa Besi Putih 1.5X2X6');

        $allSpellings = [$spaced->id, $runTogether->id, $hyphened->id];

        foreach (['klem 1 1/2', 'klem 11/2', 'klem 1-1/2', 'klem 1 1/2"', '1 1/2 klem'] as $term) {
            $found = array_column($this->lookup($term)->assertOk()->json('data'), 'id');
            sort($found);

            $this->assertSame($allSpellings, $found, $term);
        }

        foreach (['pipa 1,5x2x6', 'pipa 1.5x2x6'] as $term) {
            $found = array_column($this->lookup($term)->assertOk()->json('data'), 'id');
            sort($found);

            $this->assertSame([$commaDecimal->id, $pointDecimal->id], $found, $term);
        }
    }

    public function test_a_size_and_a_fraction_typed_apart_are_still_two_words(): void
    {
        $profile = $this->sellableProduct('Profil Hollow 350 Sambungan 1/2');
        $this->sellableProduct('Profil Hollow 350 Sambungan');

        $this->assertSame([$profile->id], array_column($this->lookup('profil 350 1/2')->assertOk()->json('data'), 'id'));
    }

    public function test_a_name_that_begins_with_a_word_typed_comes_before_one_that_only_mentions_it(): void
    {
        $clamp = $this->sellableProduct('Klem Pipa Plat');
        $wrench = $this->sellableProduct('Kunci Pipa 10');
        $pvc = $this->sellableProduct('Pipa PVC 3');
        $iron = $this->sellableProduct('Pipa Besi 1');

        $this->assertSame([$iron->id, $pvc->id, $clamp->id, $wrench->id], array_column($this->lookup('pipa')->assertOk()->json('data'), 'id'));
        $this->assertSame([$iron->id, $pvc->id, $clamp->id, $wrench->id], array_column($this->lookup('PIPA')->assertOk()->json('data'), 'id'));
    }

    public function test_a_name_beginning_with_a_typed_word_comes_before_the_whole_phrase_and_a_chosen_order_overrules_both(): void
    {
        $phraseOnly = $this->sellableProduct('Aksesori Pipa PVC 3');
        $startsWithWord = $this->sellableProduct('Pipa Besi 3 PVC');

        $this->assertSame([$startsWithWord->id, $phraseOnly->id], array_column($this->lookup('pipa pvc')->assertOk()->json('data'), 'id'));
        $this->assertSame([$phraseOnly->id, $startsWithWord->id], $this->lookupSorted('pipa pvc', 'name:asc'));
    }

    public function test_the_name_of_the_category_is_searched_too(): void
    {
        $avian = $this->sellableProduct('Avian 192 100CC', '10', ['category_id' => $this->categoryNamed('Cat')]);
        $this->sellableProduct('Aries 686 5KG', '10', ['category_id' => $this->categoryNamed('Cat')]);
        $this->sellableProduct('Avian Kuas 2', '10', ['category_id' => $this->categoryNamed('Kuas')]);

        $this->assertSame([$avian->id], array_column($this->lookup('cat avian 192')->assertOk()->json('data'), 'id'));
        $this->assertCount(2, $this->lookup('cat')->assertOk()->json('data'));
    }

    private function categoryNamed(string $name): int
    {
        return $this->store->run(fn (): int => Category::query()->firstOrCreate(['name' => $name])->id);
    }

    public function test_a_quantity_is_found_with_or_without_the_space_and_in_any_abbreviation_of_the_unit(): void
    {
        $closed = $this->sellableProduct('Semen Merah 5KG');
        $spaced = $this->sellableProduct('Semen Biru 5 KG');
        $this->sellableProduct('Semen Hijau 10KG');
        $liter = $this->sellableProduct('Thinner 1 LTR');
        $shortLiter = $this->sellableProduct('Thinner Super 1L');
        $this->sellableProduct('Thinner 5L');
        $decimal = $this->sellableProduct('Politur 0,8 L');

        foreach (['semen 5kg', 'semen 5 kg', 'semen 5 KG'] as $term) {
            $found = array_column($this->lookup($term)->assertOk()->json('data'), 'id');
            sort($found);

            $this->assertSame([$closed->id, $spaced->id], $found, $term);
        }

        foreach (['thinner 1 l', 'thinner 1ltr', 'thinner 1 lt', 'thinner 1liter'] as $term) {
            $found = array_column($this->lookup($term)->assertOk()->json('data'), 'id');
            sort($found);

            $this->assertSame([$liter->id, $shortLiter->id], $found, $term);
        }

        $this->assertSame([$decimal->id], array_column($this->lookup('politur 0.8l')->assertOk()->json('data'), 'id'));
    }

    public function test_items_with_the_same_name_are_listed_dearest_first_whatever_the_stock(): void
    {
        $cheap = $this->sellableProduct('Cat Sama', '10');
        $dear = $this->sellableProduct('Cat Sama', '10');
        $soldOutButDearest = $this->sellableProduct('Cat Sama', '0');
        $firstByName = $this->sellableProduct('Cat Abjad', '10');

        $this->priceItAt($cheap, '20000');
        $this->priceItAt($dear, '70000');
        $this->priceItAt($soldOutButDearest, '900000');
        $this->priceItAt($firstByName, '1000');

        $found = array_column($this->lookup('cat')->assertOk()->json('data'), 'id');

        $this->assertSame([$firstByName->id, $soldOutButDearest->id, $dear->id, $cheap->id], $found);
    }

    public function test_stock_only_breaks_a_tie_of_name_and_price(): void
    {
        $soldOut = $this->sellableProduct('Cat Kembar', '0');
        $inStock = $this->sellableProduct('Cat Kembar', '5');

        $this->priceItAt($soldOut, '30000');
        $this->priceItAt($inStock, '30000');

        $found = array_column($this->lookup('cat')->assertOk()->json('data'), 'id');

        $this->assertSame([$inStock->id, $soldOut->id], $found);
    }

    public function test_the_results_come_in_pages_and_tell_whether_there_is_more(): void
    {
        foreach (range(1, 25) as $number) {
            $this->sellableProduct('Cat '.str_pad((string) $number, 2, '0', STR_PAD_LEFT));
        }

        $first = $this->lookupPage('cat', 1)->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('has_more', true);
        $second = $this->lookupPage('cat', 2)->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('has_more', false);

        $ids = array_merge(array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id'));

        $this->assertCount(25, array_unique($ids));
    }

    public function test_exactly_one_full_page_has_no_more(): void
    {
        foreach (range(1, 20) as $number) {
            $this->sellableProduct('Cat '.$number);
        }

        $this->lookup('cat')->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('has_more', false);
    }

    public function test_a_scanned_sku_barcode_finds_that_item_alone(): void
    {
        $brush = $this->sellableProduct('Kuas', '100', ['sku' => 'MU0496']);
        $this->sellableProduct('Kuas Besar', '100', ['sku' => 'MU0497']);

        $this->lookup('MU0496')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $brush->id);
    }

    public function test_a_scanned_packaging_barcode_finds_that_item_and_tells_its_barcode(): void
    {
        $brush = $this->sellableProduct('Kuas', '100', ['sku' => 'MU0496', 'barcode' => '8993175530012']);
        $this->sellableProduct('Kuas Besar', '100', ['sku' => 'MU0497']);

        $this->lookup('8993175530012')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $brush->id)
            ->assertJsonPath('data.0.barcode', '8993175530012');
    }

    public function test_inactive_items_and_units_not_for_sale_are_left_out(): void
    {
        $this->sellableProduct('Kuas Lama', '10', ['is_active' => false]);
        $brush = $this->sellableProduct('Kuas Baru');
        $this->store->run(fn () => $this->unitOf($brush, 'DUS')->update(['is_sellable' => false]));

        $this->lookup('kuas')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Kuas Baru')
            ->assertJsonCount(1, 'data.0.units');
    }

    public function test_a_unit_whose_conversion_is_not_confirmed_is_not_offered(): void
    {
        $brush = $this->sellableProduct('Kuas');
        $this->store->run(fn () => $this->unitOf($brush, 'DUS')->update(['is_conversion_confirmed' => false]));

        $this->lookup('kuas')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonCount(1, 'data.0.units')
            ->assertJsonPath('data.0.units.0.code', 'PCS');
    }

    public function test_an_item_with_no_unit_for_sale_is_left_out(): void
    {
        $brush = $this->sellableProduct('Kuas');
        $this->store->run(fn () => $brush->productUnits()->update(['is_sellable' => false]));

        $this->lookup('kuas')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_stock_shown_is_that_of_the_warehouse_of_the_open_shift(): void
    {
        $brush = $this->sellableProduct('Kuas', '40');
        $this->store->run(function () use ($brush): void {
            $otherWarehouse = Warehouse::factory()->create();
            Stock::query()->updateOrInsert(['product_id' => $brush->id, 'warehouse_id' => $otherWarehouse->id], ['quantity' => 500]);
        });

        $this->lookup('kuas')->assertOk()->assertJsonPath('data.0.stock', '40.000');
    }

    public function test_an_item_without_a_stock_row_shows_zero_stock(): void
    {
        $brush = $this->sellableProduct('Kuas', '5');
        $this->store->run(fn () => Stock::query()->where('product_id', $brush->id)->delete());

        $this->lookup('kuas')->assertOk()->assertJsonPath('data.0.stock', '0.000');
    }

    public function test_the_lookup_is_refused_with_the_standard_error_body_without_an_open_shift(): void
    {
        $this->sellableProduct('Kuas');

        $this->lookup('kuas', as: $this->storeUser())
            ->assertStatus(409)
            ->assertJsonStructure(['code', 'message', 'more_info'])
            ->assertJsonPath('message', 'Buka shift dulu sebelum mencari barang. Bila shift Anda sudah dihitung, tunggu keputusan Admin.');
    }

    public function test_the_current_state_of_units_already_in_the_cart_is_found_by_their_ids(): void
    {
        $brush = $this->sellableProduct('Kuas Cat', '40');
        $pcs = $this->unitOf($brush, 'PCS');
        $dozen = $this->unitOf($brush, 'DUS');
        $this->store->run(fn () => $pcs->update(['selling_price' => 12500]));

        $this->actingAs($this->cashier)->getJson(route('tenant.cashier.products', ['tenant' => $this->store->code, 'units' => [$pcs->id, $dozen->id]]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $brush->id)
            ->assertJsonPath('data.0.stock', '40.000')
            ->assertJsonPath('data.0.units.0.price', '12500.00');
    }

    public function test_units_that_can_no_longer_be_sold_are_missing_from_the_cart_lookup(): void
    {
        $gone = $this->sellableProduct('Kuas Lama', '10');
        $stillSold = $this->sellableProduct('Kuas Baru', '10');
        $notSold = $this->unitOf($stillSold, 'DUS');
        $this->store->run(fn () => $gone->update(['is_active' => false]));
        $this->store->run(fn () => $notSold->update(['is_sellable' => false]));

        $this->actingAs($this->cashier)->getJson(route('tenant.cashier.products', ['tenant' => $this->store->code, 'units' => [$this->unitOf($gone, 'PCS')->id, $notSold->id]]))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_the_cart_lookup_needs_an_open_shift(): void
    {
        $this->store->run(fn () => CashShift::query()->update(['status' => 'closed']));

        $this->actingAs($this->cashier)->getJson(route('tenant.cashier.products', ['tenant' => $this->store->code, 'units' => [1]]))->assertStatus(409);
    }
}
