<?php

namespace Tests\Feature;

use App\Mail\FacturaVentaMail;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Usuario;
use App\Services\FacturaMailService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FacturaMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_admin_sale_sends_invoice_email_with_pdf_attachment(): void
    {
        Mail::fake();

        $admin = Usuario::where('correo', 'admin@inventario.com')->firstOrFail();
        $producto = Producto::activos()->firstOrFail();

        $response = $this->actingAs($admin)->post(route('admin.ventas.store'), [
            'id_cliente' => 'nuevo',
            'nuevo_cliente_nombre' => 'Cliente Factura Admin',
            'nuevo_cliente_telefono' => '3001112233',
            'nuevo_cliente_correo' => '  cliente.admin@test.com  ',
            'id_producto' => $producto->id_producto,
            'cantidad' => 1,
            'precio_unitario' => $producto->precio_venta,
        ]);

        $response->assertRedirect(route('admin.ventas'));
        $response->assertSessionHas('success', function (string $msg) {
            return str_contains($msg, 'Factura POS enviada al correo cliente.admin@test.com.');
        });

        Mail::assertSent(FacturaVentaMail::class, function (FacturaVentaMail $mail) {
            return $mail->hasTo('cliente.admin@test.com')
                && ! empty($mail->pdfContent)
                && count($mail->attachments()) === 1;
        });
    }

    public function test_vendedor_sale_sends_invoice_email_with_pdf_attachment(): void
    {
        Mail::fake();

        $vendedor = Usuario::where('correo', 'vendedor@inventario.com')->firstOrFail();
        $producto = Producto::activos()->firstOrFail();

        $response = $this->actingAs($vendedor)->post(route('vendedor.ventas.store'), [
            'id_cliente' => 'nuevo',
            'nuevo_cliente_nombre' => 'Cliente Factura Vendedor',
            'nuevo_cliente_correo' => 'cliente.vendedor@test.com',
            'id_producto' => $producto->id_producto,
            'cantidad' => 1,
            'precio_unitario' => $producto->precio_venta,
        ]);

        $response->assertRedirect(route('vendedor.ventas'));
        $response->assertSessionHas('success', function (string $msg) {
            return str_contains($msg, 'Factura POS enviada al correo cliente.vendedor@test.com.');
        });

        Mail::assertSent(FacturaVentaMail::class, function (FacturaVentaMail $mail) {
            return $mail->hasTo('cliente.vendedor@test.com')
                && ! empty($mail->pdfContent);
        });
    }

    public function test_api_v1_sale_sends_invoice_email_with_pdf_attachment(): void
    {
        Mail::fake();

        $vendedor = Usuario::where('correo', 'vendedor@inventario.com')->firstOrFail();
        $producto = Producto::activos()->firstOrFail();

        Sanctum::actingAs($vendedor);

        $response = $this->postJson('/api/v1/ventas', [
            'nuevo_cliente' => [
                'nombre' => 'Cliente Flutter API',
                'telefono' => '3105559988',
                'correo' => 'cliente.flutter@test.com',
            ],
            'items' => [
                [
                    'id_producto' => $producto->id_producto,
                    'cantidad' => 1,
                ],
            ],
        ]);

        $response->assertCreated();
        $response->assertJsonPath('success', true);
        $this->assertStringContainsString(
            'Factura POS enviada al correo cliente.flutter@test.com.',
            $response->json('message')
        );

        Mail::assertSent(FacturaVentaMail::class, function (FacturaVentaMail $mail) {
            return $mail->hasTo('cliente.flutter@test.com')
                && ! empty($mail->pdfContent);
        });
    }

    public function test_sale_without_client_email_does_not_fail_or_send_mail(): void
    {
        Mail::fake();

        $admin = Usuario::where('correo', 'admin@inventario.com')->firstOrFail();
        $clienteSinCorreo = Cliente::create([
            'nombre' => 'Cliente Mostrador Sin Correo',
            'telefono' => '3000000000',
            'correo' => null,
        ]);
        $producto = Producto::activos()->firstOrFail();

        $response = $this->actingAs($admin)->post(route('admin.ventas.store'), [
            'id_cliente' => $clienteSinCorreo->id_cliente,
            'id_producto' => $producto->id_producto,
            'cantidad' => 1,
            'precio_unitario' => $producto->precio_venta,
        ]);

        $response->assertRedirect(route('admin.ventas'));
        Mail::assertNothingSent();
    }

    public function test_factura_mail_service_handles_transport_exception_gracefully(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('Brevo API timeout'));

        $venta = \App\Models\Venta::with(['usuario', 'cliente', 'detalles.producto'])->firstOrFail();
        $venta->cliente->correo = 'error@test.com';

        $result = FacturaMailService::enviarFactura($venta);

        $this->assertFalse($result['sent']);
        $this->assertSame('error@test.com', $result['email']);
        $this->assertSame('error', $result['reason']);
    }
}
