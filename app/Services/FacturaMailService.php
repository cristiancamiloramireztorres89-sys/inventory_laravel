<?php

namespace App\Services;

use App\Mail\FacturaVentaMail;
use App\Models\Venta;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class FacturaMailService
{
    /**
     * Genera el comprobante PDF tipo POS y lo envía por correo al cliente de la venta.
     * Se ejecuta de forma síncrona para garantizar su envío en entornos Apache/Render
     * (donde fastcgi_finish_request no está disponible y defer() puede quedar abortado).
     *
     * @return array{sent: bool, email: ?string, reason: string, error: ?string}
     */
    public static function enviarFactura(Venta $venta): array
    {
        $venta->loadMissing(['usuario', 'cliente', 'detalles.producto']);

        $correo = trim((string) ($venta->cliente->correo ?? ''));

        if ($correo === '' || ! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            return [
                'sent'   => false,
                'email'  => null,
                'reason' => 'no_email',
                'error'  => null,
            ];
        }

        $mailer = (string) config('mail.default', 'log');

        if ($mailer === 'log' && ! app()->runningUnitTests()) {
            Log::warning("Factura POS de la venta #{$venta->id_venta} no enviada a {$correo}: MAIL_MAILER está configurado en 'log'.");

            return [
                'sent'   => false,
                'email'  => $correo,
                'reason' => 'mailer_not_configured',
                'error'  => 'El servidor de correo está en modo log.',
            ];
        }

        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }

        try {
            $pdfContent = Pdf::loadView('ventas.factura_pos_pdf', ['venta' => $venta])
                ->setPaper([0, 0, 226.77, 550], 'portrait')
                ->output();

            Mail::to($correo)
                ->send(new FacturaVentaMail($venta, $pdfContent));

            Log::info("Factura POS de la venta #{$venta->id_venta} enviada a {$correo} vía [{$mailer}].");

            return [
                'sent'   => true,
                'email'  => $correo,
                'reason' => 'ok',
                'error'  => null,
            ];
        } catch (\Throwable $e) {
            Log::warning("Error al enviar factura por correo para la venta #{$venta->id_venta} a {$correo} vía [{$mailer}]: " . $e->getMessage());

            return [
                'sent'   => false,
                'email'  => $correo,
                'reason' => 'error',
                'error'  => $e->getMessage(),
            ];
        }
    }
}
