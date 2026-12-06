<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\ManageProducts;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\InventoryWorkflow;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class MasterDataAndAccountsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_product_is_searchable_after_creation_and_stays_listed_after_deactivation(): void
    {
        $this->actingAs($this->userWithRoles('admin', 'purchasing', 'warehouse'));

        Livewire::test(ManageProducts::class)
            ->callAction('create', data: ['sku' => 'BOLT-001', 'name' => '六角螺栓', 'unit' => '盒', 'is_active' => true])
            ->assertHasNoFormErrors();

        $product = Product::query()->where('sku', 'BOLT-001')->sole();
        $this->assertSame('0.000', $product->stockBalance->quantity);
        $other = Product::query()->createQuietly(['sku' => 'NUT-001', 'name' => '螺帽', 'unit' => '包']);
        $this->assertSame('0.000', $other->stockBalance->quantity);

        Livewire::test(ManageProducts::class)
            ->searchTable('BOLT-001')
            ->assertCanSeeTableRecords([$product])
            ->assertCanNotSeeTableRecords([$other])
            ->callAction(TestAction::make('edit')->table($product), data: ['is_active' => false])
            ->assertHasNoFormErrors()
            ->assertCanSeeTableRecords([$product]);

        $this->assertFalse($product->fresh()->is_active);
        $this->assertSame('0.000', $product->fresh()->stockBalance->quantity);
    }

    public function test_inventory_unit_stays_fixed_after_a_document_uses_the_product(): void
    {
        $manager = $this->userWithRoles('manager');
        $this->actingAs($manager);

        $product = Product::create(['sku' => 'UNIT-001', 'name' => '庫存驗證', 'unit' => '盒']);
        $product->update(['unit' => '包']);
        $opening = app(InventoryWorkflow::class)->saveDraft($manager, 'opening', '2026-11-25', [
            ['product_id' => $product->id, 'quantity' => '30'],
        ]);
        app(InventoryWorkflow::class)->post($manager, $opening);

        Livewire::test(ManageProducts::class)
            ->callAction(TestAction::make('edit')->table($product), data: ['unit' => '個'])
            ->assertHasFormErrors(['unit']);
        $this->assertSame('包', $product->fresh()->unit);
        $this->assertSame('30.000', $product->stockBalance->quantity);
    }

    public function test_administrator_can_create_and_disable_accounts_and_changes_are_recorded(): void
    {
        $administrator = $this->userWithRoles('admin');
        $this->actingAs($administrator);
        $issuer = $this->role('material_issuer');
        $warehouse = $this->role('warehouse');

        Livewire::test(ManageUsers::class)
            ->callAction('create', data: [
                'name' => '張小玉',
                'email' => 'issuer@example.test',
                'password' => 'initial-test-password',
                'role_ids' => [$issuer->id],
                'is_active' => true,
            ])
            ->assertHasNoFormErrors();

        $account = User::query()->where('email', 'issuer@example.test')->sole();
        $this->assertTrue(Hash::check('initial-test-password', $account->password));
        $this->assertSame(['material_issuer'], $account->roles()->pluck('key')->all());

        Livewire::test(ManageUsers::class)
            ->callAction(TestAction::make('edit')->table($account), data: [
                'role_ids' => [$warehouse->id],
                'is_active' => false,
            ])
            ->assertHasNoFormErrors();

        $account->refresh();
        $this->assertFalse($account->is_active);
        $this->assertTrue(Hash::check('initial-test-password', $account->password));
        $this->assertSame(['warehouse'], $account->roles()->pluck('key')->all());

        $audit = AuditLog::query()->where('auditable_type', User::class)->where('auditable_id', $account->id);
        $this->assertSame($administrator->id, (clone $audit)->where('action', 'user.created')->sole()->user_id);
        $roleChange = (clone $audit)->where('action', 'user.roles_changed')->latest('id')->firstOrFail()->data;
        $this->assertSame(['material_issuer'], $roleChange['before']);
        $this->assertSame(['warehouse'], $roleChange['after']);
        $statusChange = (clone $audit)->where('action', 'user.status_changed')->sole()->data;
        $this->assertTrue($statusChange['before']);
        $this->assertFalse($statusChange['after']);
    }

    public function test_warehouse_user_cannot_open_account_administration(): void
    {
        $this->actingAs($this->userWithRoles('warehouse'))
            ->get(UserResource::getUrl(panel: 'admin'))
            ->assertForbidden();
    }

    public function test_first_administrator_command_requires_at_least_six_characters(): void
    {
        $this->role('admin');
        $arguments = ['email' => 'admin@example.test', '--name' => '測試管理員'];

        $this->artisan('inventory:first-admin', $arguments)
            ->expectsQuestion('請輸入至少 6 個字元的密碼', '甲乙丙丁戊')
            ->expectsQuestion('再次輸入密碼', '甲乙丙丁戊')
            ->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => $arguments['email']]);

        $this->artisan('inventory:first-admin', $arguments)
            ->expectsQuestion('請輸入至少 6 個字元的密碼', '甲乙丙丁戊己')
            ->expectsQuestion('再次輸入密碼', '甲乙丙丁戊己')
            ->assertSuccessful();
        $account = User::query()->where('email', $arguments['email'])->sole();
        $this->assertTrue($account->hasRole('admin'));
        $this->assertTrue(Hash::check('甲乙丙丁戊己', $account->password));
    }

    public function test_account_form_requires_at_least_six_characters_on_create_and_edit(): void
    {
        $this->actingAs($this->userWithRoles('admin'));
        $data = [
            'name' => '測試倉管',
            'email' => 'warehouse@example.test',
            'role_ids' => [$this->role('warehouse')->id],
            'is_active' => true,
        ];

        Livewire::test(ManageUsers::class)
            ->callAction('create', data: $data + ['password' => 'Ab!24'])
            ->assertHasFormErrors(['password']);
        $this->assertDatabaseMissing('users', ['email' => $data['email']]);

        Livewire::test(ManageUsers::class)
            ->callAction('create', data: $data + ['password' => 'Ab!247'])
            ->assertHasNoFormErrors();
        $account = User::query()->where('email', $data['email'])->sole();
        $this->assertTrue(Hash::check('Ab!247', $account->password));

        Livewire::test(ManageUsers::class)
            ->callAction(TestAction::make('edit')->table($account), data: ['password' => 'Ce!35'])
            ->assertHasFormErrors(['password']);
        $this->assertTrue(Hash::check('Ab!247', $account->refresh()->password));

        Livewire::test(ManageUsers::class)
            ->callAction(TestAction::make('edit')->table($account), data: ['password' => 'Ce!358'])
            ->assertHasNoFormErrors();
        $this->assertTrue(Hash::check('Ce!358', $account->refresh()->password));
    }

    public function test_administrator_cannot_remove_their_own_administrative_role(): void
    {
        $administrator = $this->userWithRoles('admin');
        $issuer = $this->role('material_issuer');
        $this->actingAs($administrator);

        Livewire::test(ManageUsers::class)
            ->callAction(TestAction::make('edit')->table($administrator), data: ['role_ids' => [$issuer->id]])
            ->assertHasFormErrors(['role_ids']);

        $this->assertSame(['admin'], $administrator->roles()->pluck('key')->all());
    }

    private function userWithRoles(string ...$keys): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach(array_map(fn (string $key): int => $this->role($key)->id, $keys));

        return $user;
    }

    private function role(string $key): Role
    {
        return Role::query()->firstOrCreate(['key' => $key], ['name' => $key]);
    }
}
