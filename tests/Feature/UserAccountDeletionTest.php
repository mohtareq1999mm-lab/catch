<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserType;
use App\Models\UserDeviceToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\User;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesTestTables;
use Tests\TestCase;

class UserAccountDeletionTest extends TestCase
{
    use DatabaseTransactions;
    use CreatesTestTables;

    private const ENDPOINT = '/api/v1/user/account';

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');

        if (!Schema::hasTable('users')) {
            $this->createAllTestTables();
        }
    }

    public function test_customer_can_delete_own_account_while_preserving_orders(): void
    {
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'api']);

        $user = User::create([
            'name' => 'Test Customer',
            'email' => 'customer@example.com',
            'password' => Hash::make('password'),
            'type' => UserType::USER->value,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $user->assignRole('customer');

        $user->createToken('auth_token');

        $device = UserDeviceToken::create([
            'user_id' => $user->id,
            'token' => 'device-token-123',
            'platform' => 'ios',
            'is_active' => true,
        ]);

        $order = Order::create([
            'user_id' => $user->id,
            'name' => 'Test Customer',
            'user_phone' => '01000000000',
            'user_email' => 'customer@example.com',
            'address' => ['street' => '123 Main St'],
            'total_price' => 150.00,
            'price' => 150.00,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($user);

        $response = $this->deleteJson(self::ENDPOINT);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', __('message.MESSAGE.ACCOUNT_DELETED_SUCCESSFULLY'));

        $this->assertSoftDeleted('users', ['id' => $user->id]);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'user_id' => $user->id,
            'deleted_at' => null,
        ]);

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'tokenable_type' => User::class,
        ]);

        $this->assertDatabaseHas('user_device_tokens', [
            'id' => $device->id,
            'is_active' => false,
        ]);
    }

    public function test_admin_user_cannot_self_delete_via_customer_endpoint(): void
    {
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'api']);

        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'type' => UserType::ADMIN->value,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $admin->assignRole('super_admin');

        Sanctum::actingAs($admin);

        $response = $this->deleteJson(self::ENDPOINT);

        $response->assertStatus(403)
            ->assertJsonPath('success', false);

        $this->assertNotSoftDeleted('users', ['id' => $admin->id]);
    }

    public function test_unauthenticated_user_cannot_delete_account(): void
    {
        $this->deleteJson(self::ENDPOINT)->assertStatus(401);
    }

    public function test_account_deletion_messages_are_translated_to_arabic(): void
    {
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'api']);

        $customer = User::create([
            'name' => 'Arabic Customer',
            'email' => 'ar-customer@example.com',
            'password' => Hash::make('password'),
            'type' => UserType::USER->value,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $customer->assignRole('customer');

        Sanctum::actingAs($customer);

        $this->withHeaders(['lang' => 'ar'])
            ->deleteJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'تم حذف حسابك بنجاح');

        $admin = User::create([
            'name' => 'Arabic Admin',
            'email' => 'ar-admin@example.com',
            'password' => Hash::make('password'),
            'type' => UserType::ADMIN->value,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $admin->assignRole('super_admin');

        Sanctum::actingAs($admin);

        $this->withHeaders(['lang' => 'ar'])
            ->deleteJson(self::ENDPOINT)
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'لا يمكن لحساب الأدمن حذف نفسه من هذا المسار');
    }
}
