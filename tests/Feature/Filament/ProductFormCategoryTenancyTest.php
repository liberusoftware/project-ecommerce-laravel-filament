<?php

namespace Tests\Feature\Filament;

use App\Filament\App\Resources\Products\Pages\CreateProduct;
use App\Models\ProductCategory;
use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The product form's Category select must offer only the tenant's own store's
 * categories. Filament 5 loads dynamic closure-scoped select options via
 * `getOptions()` rather than rendering them inline in the initial HTML.
 */
class ProductFormCategoryTenancyTest extends TestCase
{
    use RefreshDatabase;

    private function category(Store $store, string $name): void
    {
        ProductCategory::forceCreate([
            'name' => $name,
            'slug' => strtolower($name),
            'store_id' => $store->id,
            'team_id' => $store->team_id,
        ]);
    }

    /** @return array<int|string, string> */
    private function categoryOptionsAs(Team $team): array
    {
        Gate::before(fn () => true);
        $user = User::factory()->create(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => 'admin']);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($team);

        $schema = Livewire::test(CreateProduct::class)
            ->instance()
            ->getSchema('form');

        foreach ($schema->getFlatComponents(withActions: false, withHidden: true) as $component) {
            if ($component instanceof Select && $component->getName() === 'category_id') {
                return $component->getOptions();
            }
        }

        $this->fail('Expected category_id Select component on CreateProduct form.');
    }

    private function otherMerchant(): Store
    {
        $store = Store::factory()->create(['team_id' => Team::factory()->create()->id]);
        $this->category($store, 'TheirCategory');

        return $store;
    }

    public function test_a_storeless_team_is_not_offered_another_merchants_categories(): void
    {
        $this->otherMerchant();

        $options = $this->categoryOptionsAs(Team::factory()->create());

        $this->assertNotContains('TheirCategory', $options);
    }

    public function test_a_merchant_is_offered_only_their_own_categories(): void
    {
        $this->otherMerchant();
        $team = Team::factory()->create();
        $this->category(Store::factory()->create(['team_id' => $team->id]), 'OurCategory');

        $options = $this->categoryOptionsAs($team);

        $this->assertContains('OurCategory', $options);
        $this->assertNotContains('TheirCategory', $options);
    }
}
