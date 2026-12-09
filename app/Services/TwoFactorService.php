<?php

namespace App\Services;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Str;

/**
 * Servicio de Autenticación de Dos Factores (2FA TOTP — RFC 6238).
 * Compatible con Google Authenticator, Authy, 1Password y Bitwarden.
 */
class TwoFactorService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD_SECONDS = 30;

    private const DIGITS = 6;

    /**
     * Genera un secreto aleatorio de 160 bits codificado en Base32 (32 caracteres).
     */
    public function generarSecreto(int $longitud = 32): string
    {
        $bytes = random_bytes($longitud);
        $secreto = '';

        for ($i = 0; $i < $longitud; $i++) {
            $secreto .= self::BASE32_ALPHABET[ord($bytes[$i]) & 31];
        }

        return $secreto;
    }

    /**
     * Calcula el código TOTP de 6 dígitos para el instante dado.
     */
    public function obtenerCodigoActual(string $secret, ?int $timestamp = null): string
    {
        $timeSlice = (int) floor(($timestamp ?? time()) / self::PERIOD_SECONDS);

        return $this->generarCodigoParaVentana($secret, $timeSlice);
    }

    /**
     * Verifica un código TOTP de 6 dígitos con tolerancia de ±$window ventanas de 30s.
     */
    public function verificarCodigo(string $secret, string $code, int $window = 1): bool
    {
        $codeLimpio = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($codeLimpio) !== self::DIGITS || trim($secret) === '') {
            return false;
        }

        $currentSlice = (int) floor(time() / self::PERIOD_SECONDS);

        for ($offset = -$window; $offset <= $window; $offset++) {
            $expected = $this->generarCodigoParaVentana($secret, $currentSlice + $offset);
            if (hash_equals($expected, $codeLimpio)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Construye el URI estándar otpauth:// para apps autenticadoras.
     */
    public function generarOtpAuthUri(User $user, string $secret): string
    {
        $issuer = rawurlencode((string) config('app.name', 'RestoMaster'));
        $label = rawurlencode((string) config('app.name', 'RestoMaster').':'.$user->email);

        return "otpauth://totp/{$label}?secret={$secret}&issuer={$issuer}&algorithm=SHA1&digits=".self::DIGITS.'&period='.self::PERIOD_SECONDS;
    }

    /**
     * Genera el QR en formato SVG data-URI para escanear desde el perfil.
     */
    public function generarQrSvg(User $user, string $secret): string
    {
        $uri = $this->generarOtpAuthUri($user, $secret);
        $renderer = new ImageRenderer(
            new RendererStyle(220, 2),
            new SvgImageBackEnd
        );
        $writer = new Writer($renderer);

        return 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($uri));
    }

    /**
     * Genera códigos de recuperación de un solo uso.
     *
     * @return list<string>
     */
    public function generarCodigosRecuperacion(int $cantidad = 8): array
    {
        $codigos = [];
        for ($i = 0; $i < $cantidad; $i++) {
            $codigos[] = strtoupper(Str::random(4).'-'.Str::random(4));
        }

        return $codigos;
    }

    /**
     * Verifica y consume un código de recuperación de un solo uso.
     */
    public function consumirCodigoRecuperacion(User $user, string $code): bool
    {
        $codigos = $user->two_factor_recovery_codes;
        if (! is_array($codigos) || empty($codigos)) {
            return false;
        }

        $normalizado = strtoupper(trim($code));
        foreach ($codigos as $indice => $almacenado) {
            if (is_string($almacenado) && hash_equals(strtoupper($almacenado), $normalizado)) {
                unset($codigos[$indice]);
                $user->forceFill([
                    'two_factor_recovery_codes' => array_values($codigos),
                ])->save();

                return true;
            }
        }

        return false;
    }

    private function generarCodigoParaVentana(string $secret, int $timeSlice): string
    {
        $key = $this->base32Decode($secret);
        $time = pack('N*', 0).pack('N*', $timeSlice);
        $hash = hash_hmac('sha1', $time, $key, true);
        $offset = ord($hash[19]) & 0x0F;

        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        $otp = $binary % (10 ** self::DIGITS);

        return str_pad((string) $otp, self::DIGITS, '0', STR_PAD_LEFT);
    }

    private function base32Decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret) ?? '');
        $buffer = 0;
        $bitsLeft = 0;
        $output = '';

        $len = strlen($secret);
        for ($i = 0; $i < $len; $i++) {
            $val = strpos(self::BASE32_ALPHABET, $secret[$i]);
            if ($val === false) {
                continue;
            }
            $buffer = ($buffer << 5) | $val;
            $bitsLeft += 5;

            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $output;
    }
}
