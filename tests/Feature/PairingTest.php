<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DevicePairing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PairingTest extends TestCase
{
    use RefreshDatabase;

    public function test_der_rechner_holt_sich_einen_code(): void
    {
        $antwort = $this->postJson(route('pair.start'), [
            'name' => 'MacBook',
            'platform' => 'macos',
        ])->assertCreated();

        $pairing = DevicePairing::sole();

        $antwort->assertJson([
            'pairing_id' => $pairing->id,
            'code' => $pairing->code,
        ]);

        $this->assertMatchesRegularExpression('/^[A-Z2-9]{3}-[A-Z2-9]{3}$/', $pairing->code);
        $this->assertNull($pairing->approved_at);
        $this->assertTrue($pairing->expires_at->isFuture());
    }

    public function test_solange_niemand_bestaetigt_gibt_es_kein_token(): void
    {
        $id = $this->postJson(route('pair.start'), ['name' => 'Studio'])->json('pairing_id');

        $this->postJson(route('pair.poll'), ['pairing_id' => $id])
            ->assertStatus(202)
            ->assertJson(['status' => 'wartet']);
    }

    public function test_nach_der_bestaetigung_kommt_das_token_genau_einmal(): void
    {
        $user = User::factory()->create(['name' => 'Timo']);
        $id = $this->postJson(route('pair.start'), ['name' => 'MacBook'])->json('pairing_id');

        $this->bestaetigen($id, $user);

        $token = $this->postJson(route('pair.poll'), ['pairing_id' => $id])
            ->assertOk()
            ->assertJson(['status' => 'verbunden', 'user' => 'Timo', 'device' => 'MacBook'])
            ->json('token');

        $this->assertNotEmpty($token);
        $this->assertSame($user->id, Device::findByToken($token)?->user_id);

        // Ein zweites Abholen liefert nichts mehr.
        $this->postJson(route('pair.poll'), ['pairing_id' => $id])->assertStatus(409);
    }

    public function test_das_token_steht_nur_als_hash_in_der_datenbank(): void
    {
        $user = User::factory()->create();
        $id = $this->postJson(route('pair.start'), ['name' => 'Studio'])->json('pairing_id');
        $this->bestaetigen($id, $user);

        $token = $this->postJson(route('pair.poll'), ['pairing_id' => $id])->json('token');

        $this->assertDatabaseMissing('devices', ['token_hash' => $token]);
        $this->assertDatabaseHas('devices', ['token_hash' => hash('sha256', $token)]);
        $this->assertNull(DevicePairing::find($id)->token);
    }

    public function test_ein_abgelaufener_code_wird_abgelehnt(): void
    {
        $id = $this->postJson(route('pair.start'), ['name' => 'Alt'])->json('pairing_id');

        DevicePairing::find($id)->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->postJson(route('pair.poll'), ['pairing_id' => $id])
            ->assertStatus(410)
            ->assertJson(['status' => 'abgelaufen']);
    }

    public function test_das_gekoppelte_geraet_darf_melden(): void
    {
        $user = User::factory()->create(['name' => 'Kumpel']);
        $id = $this->postJson(route('pair.start'), ['name' => 'Studio-Mac'])->json('pairing_id');
        $this->bestaetigen($id, $user);
        $token = $this->postJson(route('pair.poll'), ['pairing_id' => $id])->json('token');

        $this->withToken($token)->postJson(route('agent.report'), ['open' => []])->assertOk();

        $this->assertNotNull(Device::sole()->last_seen_at);
    }

    /**
     * Macht, was die Bestätigungsseite im Browser macht.
     */
    private function bestaetigen(int $id, User $user): void
    {
        $pairing = DevicePairing::findOrFail($id);
        $token = Device::newToken();

        $device = Device::create([
            'user_id' => $user->id,
            'name' => $pairing->name,
            'platform' => $pairing->platform,
            'token_hash' => Device::hashToken($token),
        ]);

        $pairing->forceFill([
            'user_id' => $user->id,
            'device_id' => $device->id,
            'token' => $token,
            'approved_at' => now(),
        ])->save();
    }
}
