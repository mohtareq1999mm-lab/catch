<?php

declare(strict_types=1);

namespace Tests\Feature\Shipping;

use App\Models\Shipping\DeliveryRepresentative;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Marvel\Database\Models\User;
use Marvel\Enums\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * #173: a representative profile requires a linked user and the link is
 * unique. #155's criterion is about permissions, not the link: the profile
 * grants no staff/warehouse/admin authority.
 */
class DeliveryRepresentativeProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_representative_profile_requires_unique_linked_user_and_grants_no_permissions(): void
    {
        // The model saving hook fails closed without a linked user.
        try {
            DeliveryRepresentative::query()->create([
                'name' => 'Rep Unlinked',
                'phone' => '0500000001',
                'email' => 'rep1@example.test',
                'is_active' => true,
            ]);
            $this->fail('A representative profile without a linked user must be rejected.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Delivery representative requires a linked user.', $e->getMessage());
        }

        Role::findOrCreate('super_admin', 'api');
        Role::findOrCreate('staff', 'api');
        Role::findOrCreate('store_owner', 'api');

        $user = User::factory()->create([
            'is_active' => true,
        ]);

        $rep = DeliveryRepresentative::query()->create([
            'name' => 'Rep Linked',
            'phone' => '0500000002',
            'email' => 'rep2@example.test',
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        $user->refresh();

        $this->assertDatabaseHas('delivery_representatives', [
            'id' => $rep->id,
            'name' => 'Rep Linked',
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        // The link is unique: a second profile cannot claim the same user.
        try {
            DeliveryRepresentative::query()->create([
                'name' => 'Rep Duplicate Link',
                'user_id' => $user->id,
                'is_active' => true,
            ]);
            $this->fail('The representative user link must be unique.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('delivery_representatives_user_id_unique', $e->getMessage());
        }

        $this->assertFalse($user->hasRole('super_admin'));
        $this->assertFalse($user->hasRole('staff'));
        $this->assertFalse($user->hasRole('store_owner'));
        $this->assertCount(0, $user->roles);
        $this->assertCount(0, $user->getAllPermissions());
        $this->assertCount(0, $user->warehouses()->get());
        $this->assertFalse($user->can(Permission::VIEW_SHIPMENTS));
        $this->assertTrue(Gate::forUser($user)->denies(Permission::VIEW_SHIPMENTS));
    }
}
