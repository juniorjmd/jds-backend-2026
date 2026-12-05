<?php
declare(strict_types=1);

namespace App\Modules\Compras\Support;

final class PurchaseContentCanonicalizer
{
    public static function hash(array $document, array $lines, array $payments): string
    {
        $payload = [
            'document' => self::canonicalDocument($document),
            'lines' => self::canonicalLines($lines),
            'payments' => self::canonicalPayments($payments),
        ];

        $json = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );

        if (!is_string($json)) {
            throw new \RuntimeException('No fue posible serializar el contenido canonico de la compra', 500);
        }

        return hash('sha256', $json);
    }

    private static function canonicalDocument(array $document): array
    {
        $keys = [
            'orden',
            'idDocumentoFinal',
            'cliente',
            'id_cliente',
            'establecimiento',
            'idBodegaStock',
            'caja',
            'fecha',
            'proveedor',
            'moneda',
            'valorParcial',
            'descuento',
            'valorTotal',
            'campo_info_1',
            'campo_info_2',
            'campo_info_3',
            'num_cuotas',
            'num_dias_cuotas',
        ];
        $canonical = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $document)) {
                $canonical[$key] = in_array($key, [
                    'valorParcial',
                    'descuento',
                    'valorTotal',
                ], true)
                    ? self::decimal($document[$key])
                    : self::scalar($document[$key]);
            }
        }
        ksort($canonical);
        return $canonical;
    }

    private static function canonicalLines(array $lines): array
    {
        $canonical = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $item = [];
            foreach ([
                'id',
                'idProducto',
                'presioVenta',
                'porcent_iva',
                'presioSinIVa',
                'IVA',
                'cantidadVendida',
                'valorTotal',
                'cant_real_descontada',
                'id_existencia',
                'estado_linea_venta',
            ] as $key) {
                if (array_key_exists($key, $line)) {
                    $item[$key] = in_array($key, [
                        'presioVenta',
                        'porcent_iva',
                        'presioSinIVa',
                        'IVA',
                        'cantidadVendida',
                        'valorTotal',
                        'cant_real_descontada',
                    ], true)
                        ? self::decimal($line[$key])
                        : self::scalar($line[$key]);
                }
            }
            ksort($item);
            $canonical[] = $item;
        }
        usort($canonical, static function (array $left, array $right): int {
            $leftJson = json_encode($left, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $rightJson = json_encode($right, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return strcmp((string) $leftJson, (string) $rightJson);
        });
        return $canonical;
    }

    private static function canonicalPayments(array $payments): array
    {
        $canonical = [];
        foreach ($payments as $payment) {
            if (!is_array($payment)) {
                continue;
            }
            $item = [];
            foreach ([
                'idMedioDePago',
                'valorPagado',
                'valorTotalAPagar',
                'valorRecibido',
                'vueltos',
                'referencia',
                'num_cuotas',
                'num_dias_cuotas',
            ] as $key) {
                if (array_key_exists($key, $payment)) {
                    $item[$key] = in_array($key, [
                        'valorPagado',
                        'valorTotalAPagar',
                        'valorRecibido',
                        'vueltos',
                    ], true)
                        ? self::decimal($payment[$key])
                        : self::scalar($payment[$key]);
                }
            }
            ksort($item);
            $canonical[] = $item;
        }
        usort($canonical, static function (array $left, array $right): int {
            $leftJson = json_encode($left, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $rightJson = json_encode($right, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return strcmp((string) $leftJson, (string) $rightJson);
        });
        return $canonical;
    }

    private static function decimal(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0';
        }
        $number = sprintf('%.6F', (float) $value);
        $number = rtrim(rtrim($number, '0'), '.');
        return $number === '' ? '0' : $number;
    }

    private static function scalar(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
