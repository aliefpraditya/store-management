<?php

namespace Tests\Feature\Tenancy;

use App\Models\CentralAudit;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

/**
 * A change to a model of the central database is audited in the central database, also when it is made while a store is
 * open (the default connection is then the store's).
 */
class CentralAuditTest extends TestCase
{
    use PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_central_audit';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        config(['audit.console' => true]);
        $this->store = $this->prepareStoreDatabase(['code' => 'test_central_audit']);
    }

    public function test_a_user_changed_inside_a_store_is_audited_in_the_central_database(): void
    {
        $user = User::factory()->create(['name' => 'Lama']);
        $centralAuditsBefore = CentralAudit::query()->where('auditable_type', $user->getMorphClass())->where('auditable_id', $user->id)->count();

        $this->store->run(fn () => $user->forceFill(['name' => 'Baru'])->save());

        $this->assertSame($centralAuditsBefore + 1, CentralAudit::query()->where('auditable_type', $user->getMorphClass())->where('auditable_id', $user->id)->count());
        $this->assertSame(0, $this->store->run(fn (): int => DB::table('audits')->where('auditable_type', $user->getMorphClass())->count()));
    }

    public function test_the_audits_of_a_central_model_are_read_from_the_central_database(): void
    {
        $user = User::factory()->create(['name' => 'Lama']);
        $user->forceFill(['name' => 'Baru'])->save();

        $audit = $this->store->run(fn () => $user->audits()->latest('id')->first());

        $this->assertSame('updated', $audit->event);
        $this->assertSame('Baru', $audit->new_values['name']);
    }
}
