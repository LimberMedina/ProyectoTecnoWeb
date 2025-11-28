<?php

namespace App\Services;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

/**
 * Servicio de PagoFácil Bolivia - Integración con API Real
 */
class PagoFacilService
{
    protected $baseUrl;
    protected $apiUrl;
    protected $tcTokenService;
    protected $tcTokenSecret;

    public function __construct()
    {
        $this->baseUrl = config('services.pagofacil.base_url', 'https://masterqr.pagofacil.com.bo');
        $this->apiUrl = config('services.pagofacil.api_url', 'https://masterqr.pagofacil.com.bo/api/services/v2');
        $this->tcTokenService = config('services.pagofacil.tc_token_service');
        $this->tcTokenSecret = config('services.pagofacil.tc_token_secret');
    }

    /**
     * Autenticar y obtener Bearer token
     */
    protected function obtenerBearerToken(): string
    {
        // Verificar si hay un token en caché (válido por 1 hora)
        $tokenCacheKey = 'pagofacil_bearer_token';
        $cachedToken = Cache::get($tokenCacheKey);
        
        if ($cachedToken) {
            Log::info('🔑 [PagoFácil] Usando token en caché');
            return $cachedToken;
        }

        if (!$this->tcTokenService || !$this->tcTokenSecret) {
            throw new \Exception('Las credenciales de PagoFácil no están configuradas. Verifica PAGOFACIL_TC_TOKEN_SERVICE y PAGOFACIL_TC_TOKEN_SECRET en .env');
        }

        try {
            Log::info('🔐 [PagoFácil] Autenticando para obtener Bearer token');
            $endpoint = "{$this->apiUrl}/login";
            
            Log::info("🔍 [PagoFácil] Intentando autenticación en: {$endpoint}");

            $response = Http::timeout(10)
                ->withHeaders([
                    'tcTokenService' => $this->tcTokenService,
                    'tcTokenSecret' => $this->tcTokenSecret,
                ])
                ->post($endpoint);

            if ($response->successful()) {
                $data = $response->json();
                
                // El token está en values.accessToken según la respuesta de PagoFácil
                $token = $data['values']['accessToken'] ?? $data['accessToken'] ?? $data['token'] ?? $data['access_token'] ?? $data['data']['token'] ?? null;
                
                if ($token) {
                    // Guardar en caché por 1 hora
                    Cache::put($tokenCacheKey, $token, now()->addHour());
                    Log::info('✅ [PagoFácil] Token obtenido exitosamente');
                    return $token;
                }
                
                throw new \Exception('No se encontró el token en la respuesta: ' . json_encode($data));
            }

            throw new \Exception("Error al autenticar. Status {$response->status()}: {$response->body()}");
        } catch (\Exception $e) {
            Log::error('❌ [PagoFácil] Error al autenticar', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            throw $e;
        }
    }

    /**
     * Obtener headers con autenticación
     */
    protected function obtenerHeaders(): array
    {
        $token = $this->obtenerBearerToken();
        return [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . $token,
        ];
    }

    /**
     * Generar QR para pago (método principal de la API)
     */
    public function generateQr(array $datos): array
    {
        try {
            Log::info('🌐 [PagoFácil] Generando QR', ['datos' => $datos]);
            
            $headers = $this->obtenerHeaders();
            
            $response = Http::withHeaders($headers)
                ->post("{$this->apiUrl}/generate-qr", $datos);

            Log::info('📥 [PagoFácil] Respuesta recibida', [
                'status' => $response->status(),
                'body' => $response->json()
            ]);

            if ($response->successful()) {
                $data = $response->json();
                Log::info('✅ [PagoFácil] Respuesta exitosa de generate-qr', ['data' => $data]);
                
                // La respuesta puede estar en values según la estructura de PagoFácil
                $responseData = $data['values'] ?? $data;
                
                $result = [
                    'transactionId' => $responseData['transactionId'] ?? $responseData['transaction_id'] ?? null,
                    'qrBase64' => $responseData['qrBase64'] ?? $responseData['qr_base64'] ?? null,
                    'expirationDate' => $responseData['expirationDate'] ?? $responseData['expiration_date'] ?? null,
                ];
                
                Log::info('📊 [PagoFácil] Datos extraídos del QR', ['result' => $result]);
                
                return $result;
            }

            throw new \Exception('Error al generar QR: ' . $response->body());
        } catch (\Exception $e) {
            Log::error('❌ [PagoFácil] Error al generar QR', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            throw $e;
        }
    }

    /**
     * Generar QR para una venta online (método compatible con código existente)
     */
    public function generarQRVentaSimulado($ventaId, $monto, $glosa = null)
    {
        try {
            // Generar ID de transacción único
            $companyTransactionId = 'VENTA-' . $ventaId . '-' . time();
            
            Log::info('🔑 [PagoFácil] Generando QR para venta', [
                'venta_id' => $ventaId,
                'monto' => $monto,
                'company_transaction_id' => $companyTransactionId
            ]);

            // Preparar datos para PagoFácil
            // Normalizar APP_URL (quitar barra final si existe)
            $baseUrl = rtrim(config('app.url'), '/');
            $callbackUrl = $baseUrl . '/webhook/pagofacil-simulado/venta';
            
            Log::info('🔗 [PagoFácil] URL de callback construida', [
                'app_url' => config('app.url'),
                'base_url' => $baseUrl,
                'callback_url' => $callbackUrl
            ]);
            
            $qrData = [
                'paymentMethod' => 4, // QR Simple
                'clientName' => 'Cliente',
                'documentType' => 1, // CI
                'documentId' => '00000000',
                'phoneNumber' => '70000000',
                'email' => '',
                'paymentNumber' => $companyTransactionId,
                'amount' => (float) $monto,
                'currency' => 2, // BOB
                'clientCode' => (string) $ventaId,
                'callbackUrl' => $callbackUrl,
                'orderDetail' => [
                    [
                        'serial' => 1,
                        'product' => $glosa ?? "Venta #{$ventaId}",
                        'quantity' => 1,
                        'price' => (float) $monto,
                        'discount' => 0,
                        'total' => (float) $monto,
                    ]
                ]
            ];

            Log::info('📋 [PagoFácil] Datos preparados para venta', ['qr_data' => $qrData]);

            // Generar QR real
            $response = $this->generateQr($qrData);

            Log::info('✅ [PagoFácil] QR generado exitosamente para venta', [
                'response' => $response,
                'tiene_transactionId' => isset($response['transactionId']),
                'tiene_qrBase64' => isset($response['qrBase64']),
            ]);

            // Convertir qrBase64 a formato data URI para compatibilidad
            $qrImage = $response['qrBase64'] 
                ? 'data:image/png;base64,' . $response['qrBase64']
                : null;

            return [
                'success' => true,
                'transaction_id' => $response['transactionId'],
                'qr_image' => $qrImage,
                'status' => 'pending',
                'monto' => $monto,
                'glosa' => $glosa ?? "Venta #{$ventaId}",
                'expiration' => $response['expirationDate'] ?? now()->addHours(2)->toIso8601String()
            ];
        } catch (\Exception $e) {
            Log::error('❌ [PagoFácil] Error al generar QR para venta', [
                'venta_id' => $ventaId,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * Generar QR para pago de cuota (método compatible con código existente)
     */
    public function generarQRCuotaSimulado($cuotaId, $monto, $glosa = null)
    {
        try {
            // Generar ID de transacción único
            $companyTransactionId = 'CUOTA-' . $cuotaId . '-' . time();
            
            Log::info('🔑 [PagoFácil] Generando QR para cuota', [
                'cuota_id' => $cuotaId,
                'monto' => $monto,
                'company_transaction_id' => $companyTransactionId
            ]);

            // Preparar datos para PagoFácil
            // Normalizar APP_URL (quitar barra final si existe)
            $baseUrl = rtrim(config('app.url'), '/');
            $callbackUrl = $baseUrl . '/webhook/pagofacil-simulado/cuota';
            
            Log::info('🔗 [PagoFácil] URL de callback construida', [
                'app_url' => config('app.url'),
                'base_url' => $baseUrl,
                'callback_url' => $callbackUrl
            ]);
            
            $qrData = [
                'paymentMethod' => 4, // QR Simple
                'clientName' => 'Cliente',
                'documentType' => 1, // CI
                'documentId' => '00000000',
                'phoneNumber' => '70000000',
                'email' => '',
                'paymentNumber' => $companyTransactionId,
                'amount' => (float) $monto,
                'currency' => 2, // BOB
                'clientCode' => (string) $cuotaId,
                'callbackUrl' => $callbackUrl,
                'orderDetail' => [
                    [
                        'serial' => 1,
                        'product' => $glosa ?? "Pago Cuota #{$cuotaId}",
                        'quantity' => 1,
                        'price' => (float) $monto,
                        'discount' => 0,
                        'total' => (float) $monto,
                    ]
                ]
            ];

            Log::info('📋 [PagoFácil] Datos preparados para cuota', ['qr_data' => $qrData]);

            // Generar QR real
            $response = $this->generateQr($qrData);

            Log::info('✅ [PagoFácil] QR generado exitosamente para cuota', [
                'response' => $response,
                'tiene_transactionId' => isset($response['transactionId']),
                'tiene_qrBase64' => isset($response['qrBase64']),
            ]);

            // Convertir qrBase64 a formato data URI para compatibilidad
            $qrImage = $response['qrBase64'] 
                ? 'data:image/png;base64,' . $response['qrBase64']
                : null;

            return [
                'success' => true,
                'transaction_id' => $response['transactionId'],
                'qr_image' => $qrImage,
                'status' => 'pending',
                'monto' => $monto,
                'glosa' => $glosa ?? "Pago Cuota #{$cuotaId}",
                'expiration' => $response['expirationDate'] ?? now()->addHours(2)->toIso8601String()
            ];
        } catch (\Exception $e) {
            Log::error('❌ [PagoFácil] Error al generar QR para cuota', [
                'cuota_id' => $cuotaId,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * Consultar estado de transacción
     */
    public function consultarTransaccion(string $transactionId): array
    {
        try {
            Log::info('🔍 [PagoFácil] Consultando transacción', [
                'pagofacil_transaction_id' => $transactionId,
            ]);

            $headers = $this->obtenerHeaders();

            $body = [
                'pagofacilTransactionId' => $transactionId,
            ];

            Log::info("📤 [PagoFácil] Enviando consulta", [
                'endpoint' => "{$this->apiUrl}/query-transaction",
                'body' => $body
            ]);

            $response = Http::withHeaders($headers)
                ->post("{$this->apiUrl}/query-transaction", $body);

            Log::info("📥 [PagoFácil] Respuesta recibida", [
                'status' => $response->status(),
                'body' => $response->json()
            ]);

            if ($response->successful()) {
                $data = $response->json();
                Log::info('✅ [PagoFácil] Consulta exitosa', ['data' => $data]);
                return $data;
            }

            throw new \Exception('Error al consultar transacción: Status ' . $response->status() . ' - ' . $response->body());
        } catch (\Exception $e) {
            Log::error('❌ [PagoFácil] Error al consultar transacción', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            throw $e;
        }
    }

    /**
     * Verificar estado de pago (método compatible con código existente)
     */
    public function verificarEstadoPago($transactionId)
    {
        try {
            $result = $this->consultarTransaccion($transactionId);
            
            $responseData = $result['values'] ?? [];
            $paymentStatus = $responseData['paymentStatus'] ?? null;
            
            $status = (int) $paymentStatus;
            
            // Mapear estados de PagoFácil a estados del sistema
            $statusMap = [
                1 => 'pending',
                2 => 'completed',
                3 => 'cancelled',
                4 => 'expired',
            ];
            
            $statusString = $statusMap[$status] ?? 'pending';
            
            return [
                'success' => true,
                'transaction_id' => $transactionId,
                'status' => $statusString,
                'mensaje' => $statusString === 'completed' 
                    ? 'Pago confirmado exitosamente' 
                    : 'Pago pendiente de confirmación'
            ];
        } catch (\Exception $e) {
            Log::error('❌ [PagoFácil] Error al verificar estado', [
                'error' => $e->getMessage()
            ]);
            
            return [
                'success' => false,
                'transaction_id' => $transactionId,
                'status' => 'pending',
                'mensaje' => 'Error al verificar estado: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Simular confirmación de pago (mantener para compatibilidad con endpoints de prueba)
     */
    public function simularConfirmacionPago($transactionId)
    {
        Log::info("Simulando confirmación de pago", ['transaction_id' => $transactionId]);

        return [
            'success' => true,
            'transaction_id' => $transactionId,
            'status' => 'completed',
            'fecha_pago' => now()->toIso8601String(),
            'mensaje' => 'Pago simulado confirmado exitosamente'
        ];
    }

    /**
     * Validar webhook simulado (mantener para compatibilidad)
     */
    public function validarWebhookSimulado($data)
    {
        $requiredFields = ['transaction_id', 'status'];
        
        foreach ($requiredFields as $field) {
            if (!isset($data[$field])) {
                Log::warning("Webhook simulado inválido: falta campo {$field}");
                return false;
            }
        }

        return true;
    }

    /**
     * Determinar si es una transacción de venta o cuota
     */
    public function getTipoTransaccion($transactionId)
    {
        if (Str::startsWith($transactionId, 'PF-VENTA-') || Str::startsWith($transactionId, 'VENTA-')) {
            return 'venta';
        } elseif (Str::startsWith($transactionId, 'PF-CUOTA-') || Str::startsWith($transactionId, 'CUOTA-')) {
            return 'cuota';
        }
        
        return 'unknown';
    }
}
