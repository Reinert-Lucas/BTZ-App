<?php

use App\Jobs\NotificarAvisoAsignado;
use App\Models\Aviso;
use App\Models\Cliente;
use App\Models\Trabajo;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('operators only see their own notices while administrators see all notices', function () {
    $operario = Usuario::factory()->operario()->create();
    $otroOperario = Usuario::factory()->operario()->create();
    $aviso = Aviso::factory()->create(['usuario_id' => $operario->usuario_id]);
    Aviso::factory()->create(['usuario_id' => $otroOperario->usuario_id]);

    Sanctum::actingAs($operario);
    $this->getJson('/api/avisos')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $aviso->aviso_id);

    Sanctum::actingAs(Usuario::factory()->create(['rol' => 'admin']));
    $this->getJson('/api/avisos')->assertOk()->assertJsonCount(2, 'data');
});

test('notices are ordered by creation date, scheduled date and resolved status', function () {
    $admin = Usuario::factory()->create(['rol' => 'admin']);
    $tomorrow = Aviso::factory()->create([
        'fecha' => '2026-12-01',
        'hora' => '08:00',
        'urgencia' => 'urgente',
        'created_at' => '2026-11-30 09:00:00',
        'updated_at' => '2026-11-30 09:00:00',
    ]);
    $today = Aviso::factory()->create([
        'fecha' => '2026-11-30',
        'hora' => '18:00',
        'urgencia' => 'baja',
        'created_at' => '2026-11-30 10:00:00',
        'updated_at' => '2026-11-30 10:00:00',
    ]);
    $cancelado = Aviso::factory()->cancelado()->create([
        'fecha' => '2026-11-01',
        'created_at' => '2026-12-01 10:00:00',
        'updated_at' => '2026-12-01 10:00:00',
    ]);
    $finalizado = Aviso::factory()->finalizado()->create([
        'fecha' => '2026-10-01',
        'created_at' => '2026-12-01 09:00:00',
        'updated_at' => '2026-12-01 09:00:00',
    ]);
    Sanctum::actingAs($admin);

    $this->getJson('/api/avisos')
        ->assertOk()
        ->assertJsonPath('data.0.id', $today->aviso_id)
        ->assertJsonPath('data.1.id', $tomorrow->aviso_id)
        ->assertJsonPath('data.2.id', $cancelado->aviso_id)
        ->assertJsonPath('data.3.id', $finalizado->aviso_id);
});

test('creating a notice defaults it to pending and queues an assignment notification', function () {
    Queue::fake();
    $admin = Usuario::factory()->create(['rol' => 'admin']);
    $operario = Usuario::factory()->operario()->create();
    $cliente = Cliente::factory()->create();
    Sanctum::actingAs($admin);

    $response = $this->postJson('/api/avisos', [
        'fecha' => '2026-11-06',
        'hora' => '10:30',
        'direccion' => 'Calle de prueba 123',
        'telefono' => '1122334455',
        'urgencia' => 'media',
        'usuario_id' => $operario->usuario_id,
        'cliente_id' => $cliente->cliente_id,
    ]);

    $response->assertCreated()->assertJsonPath('data.estado', 'pendiente');
    Queue::assertPushed(NotificarAvisoAsignado::class);
    $this->assertDatabaseHas('avisos', [
        'aviso_id' => $response->json('data.id'),
        'estado' => 'pendiente',
    ]);
});

test('notice phone accepts up to 255 characters', function () {
    Queue::fake();
    $admin = Usuario::factory()->create(['rol' => 'admin']);
    $operario = Usuario::factory()->operario()->create();
    $cliente = Cliente::factory()->create();
    Sanctum::actingAs($admin);

    $payload = [
        'fecha' => '2026-11-06',
        'hora' => '10:30',
        'direccion' => 'Calle de prueba 123',
        'telefono' => str_repeat('1', 255),
        'urgencia' => 'media',
        'usuario_id' => $operario->usuario_id,
        'cliente_id' => $cliente->cliente_id,
    ];

    $this->postJson('/api/avisos', $payload)
        ->assertCreated()
        ->assertJsonPath('data.telefono', $payload['telefono']);

    $payload['telefono'] = str_repeat('1', 256);
    $this->postJson('/api/avisos', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['telefono']);
});

test('a notice without a submitted job cannot be marked finalized', function () {
    $admin = Usuario::factory()->create(['rol' => 'admin']);
    $aviso = Aviso::factory()->create();
    Sanctum::actingAs($admin);

    $this->putJson('/api/avisos/' . $aviso->aviso_id, [
        'fecha' => substr((string) $aviso->fecha, 0, 10),
        'hora' => $aviso->hora,
        'direccion' => $aviso->direccion,
        'telefono' => $aviso->telefono,
        'mensaje' => $aviso->mensaje,
        'observacion' => $aviso->observacion,
        'estado' => 'finalizado',
        'urgencia' => $aviso->urgencia,
        'usuario_id' => $aviso->usuario_id,
        'cliente_id' => $aviso->cliente_id,
    ])->assertConflict();

    $this->assertDatabaseHas('avisos', [
        'aviso_id' => $aviso->aviso_id,
        'estado' => 'pendiente',
    ]);
});

test('a notice with a submitted job cannot be deleted', function () {
    $admin = Usuario::factory()->create(['rol' => 'admin']);
    $aviso = Aviso::factory()->finalizado()->create();
    Trabajo::factory()->create(['aviso_id' => $aviso->aviso_id]);
    Sanctum::actingAs($admin);

    $this->deleteJson('/api/avisos/' . $aviso->aviso_id)->assertConflict();
    $this->assertDatabaseHas('avisos', ['aviso_id' => $aviso->aviso_id, 'deleted_at' => null]);
});

test('notice creation validates the assigned operator and client', function () {
    Sanctum::actingAs(Usuario::factory()->create(['rol' => 'admin']));

    $this->postJson('/api/avisos', [
        'fecha' => '2026-11-06',
        'hora' => '10:30',
        'direccion' => 'Calle de prueba 123',
        'telefono' => '1122334455',
        'urgencia' => 'media',
        'usuario_id' => 99999,
        'cliente_id' => 99999,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['usuario_id', 'cliente_id']);
});
