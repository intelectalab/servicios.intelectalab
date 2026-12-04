<?php

namespace Tests\Feature;

use App\Mail\SuperAdminInvitationMail;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

class SuperAdminUsersManagementTest extends TestCase
{
    use DatabaseTransactions;
    use PlatformSession;

    public function test_super_admin_can_list_invite_resend_revoke_and_reactivate(): void
    {
        Mail::fake();
        $admin = $this->superAdmin();
        $this->signIn($admin);

        // 1. Listar superadmins
        $this->getJson('/api/v1/superadmin/users')
            ->assertOk()
            ->assertJsonStructure(['summary' => ['total', 'active', 'pending', 'disabled'], 'data']);

        // 2. Invitar un nuevo superadmin
        $email = 'nuevo-sa-'.Str::lower(Str::random(6)).'@ejemplo.test';
        $res = $this->postJson('/api/v1/superadmin/users', [
            'email' => strtoupper($email),
            'name' => 'Carlos Ruiz',
        ])->assertCreated();

        $userId = $res->json('user.id');
        $created = User::findOrFail($userId);
        $this->assertTrue((bool) $created->is_super_admin);
        $this->assertSame('ACTIVE', $created->status);
        $this->assertTrue((bool) $created->mfa_enabled);
        $this->assertSame('Carlos Ruiz', $created->name);
        Mail::assertSent(SuperAdminInvitationMail::class, 1);
        $this->assertDatabaseHas('platform_audit_logs', [
            'user_id' => $admin->id,
            'action' => 'platform.super_admin_invited',
            'entity_id' => $created->id,
        ]);

        // 3. Reenviar invitación mientras no ha ingresado
        $this->postJson("/api/v1/superadmin/users/{$userId}/resend-invitation")->assertOk();
        Mail::assertSent(SuperAdminInvitationMail::class, 2);
        $this->assertDatabaseHas('platform_audit_logs', [
            'user_id' => $admin->id,
            'action' => 'platform.super_admin_reinvited',
            'entity_id' => $created->id,
        ]);

        // 4. No puede revocarse a sí mismo
        $this->postJson("/api/v1/superadmin/users/{$admin->id}/revoke")->assertStatus(422);

        // 5. Revocar al nuevo superadmin
        $this->postJson("/api/v1/superadmin/users/{$userId}/revoke")->assertOk();
        $this->assertSame('DISABLED', $created->fresh()->status);
        $this->assertDatabaseHas('platform_audit_logs', [
            'user_id' => $admin->id,
            'action' => 'platform.super_admin_revoked',
            'entity_id' => $created->id,
        ]);

        // 6. Reactivar al superadmin (al no haber ingresado nunca, reenvía invitación)
        $this->postJson("/api/v1/superadmin/users/{$userId}/reactivate")->assertOk();
        $this->assertSame('ACTIVE', $created->fresh()->status);
        Mail::assertSent(SuperAdminInvitationMail::class, 3);
        $this->assertDatabaseHas('platform_audit_logs', [
            'user_id' => $admin->id,
            'action' => 'platform.super_admin_reactivated',
            'entity_id' => $created->id,
        ]);
    }

    public function test_cannot_invite_existing_company_user_or_already_logged_in_superadmin(): void
    {
        Mail::fake();
        $admin = $this->superAdmin();
        $this->signIn($admin);

        $companyUser = User::create([
            'email' => 'tenant-'.Str::lower(Str::random(6)).'@ejemplo.test',
            'password_hash' => bcrypt('Secret123'),
            'name' => 'Usuario Empresa',
            'status' => 'ACTIVE',
        ]);

        $this->postJson('/api/v1/superadmin/users', [
            'email' => $companyUser->email,
            'name' => 'Intento',
        ])->assertStatus(422);

        $this->assertFalse((bool) $companyUser->fresh()->is_super_admin);

        $other = $this->superAdmin();
        $other->forceFill(['last_login_at' => now()])->save();

        $this->postJson('/api/v1/superadmin/users', [
            'email' => $other->email,
        ])->assertStatus(422);

        $this->postJson("/api/v1/superadmin/users/{$other->id}/resend-invitation")->assertStatus(422);
        Mail::assertNothingSent();
    }
}
