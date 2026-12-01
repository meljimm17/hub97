<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\StaffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_is_disabled(): void
    {
        $this->get('/register')->assertNotFound();
        $this->assertFalse(app('router')->has('register'));
    }

    public function test_guests_are_redirected_to_login_from_workspaces(): void
    {
        foreach (['/owner/dashboard', '/cashier/pos', '/kitchen/display'] as $uri) {
            $this->get($uri)->assertRedirect('/login');
        }
    }

    /**
     * @return array<string, array{UserRole, array<string, int>}>
     */
    public static function accessMatrix(): array
    {
        return [
            'owner' => [UserRole::Owner, ['/owner/dashboard' => 200, '/cashier/pos' => 200, '/kitchen/display' => 200]],
            'cashier' => [UserRole::Cashier, ['/owner/dashboard' => 403, '/cashier/pos' => 200, '/kitchen/display' => 403]],
            'kitchen' => [UserRole::KitchenChief, ['/owner/dashboard' => 403, '/cashier/pos' => 403, '/kitchen/display' => 200]],
        ];
    }

    /**
     * @param  array<string, int>  $expected
     */
    #[DataProvider('accessMatrix')]
    public function test_role_middleware_enforces_workspace_access(UserRole $role, array $expected): void
    {
        $user = User::factory()->role($role)->create();

        foreach ($expected as $uri => $status) {
            $this->actingAs($user)->get($uri)->assertStatus($status);
        }
    }

    public function test_dashboard_redirects_to_role_home(): void
    {
        $this->actingAs(User::factory()->kitchenChief()->create())
            ->get('/dashboard')
            ->assertRedirect('/kitchen/display');
    }

    public function test_authenticated_users_visiting_login_go_to_role_home(): void
    {
        $this->actingAs(User::factory()->cashier()->create())
            ->get('/login')
            ->assertRedirect('/cashier/pos');
    }

    public function test_deactivated_user_is_logged_out_by_role_middleware(): void
    {
        $user = User::factory()->cashier()->inactive()->create();

        $this->actingAs($user)->get('/cashier/pos')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_seeded_demo_accounts_log_in_to_their_workspaces(): void
    {
        $this->seed(StaffSeeder::class);
        $this->seed(StaffSeeder::class); // idempotent

        $this->assertSame(3, User::query()->count());

        foreach (['admin' => ['admin123', '/owner/dashboard'], 'cashier' => ['cashier123', '/cashier/pos'], 'kitchen' => ['kitchen123', '/kitchen/display']] as $username => [$password, $home]) {
            Volt::test('pages.auth.login')
                ->set('form.login', $username)
                ->set('form.password', $password)
                ->call('login')
                ->assertHasNoErrors()
                ->assertRedirect($home);

            auth()->logout();
        }
    }
}
