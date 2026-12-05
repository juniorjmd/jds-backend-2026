<?php
require_once __DIR__ . '/../../vendor/autoload.php';

use App\Modules\Compras\Support\PurchaseContentCanonicalizer;

class PurchaseContentCanonicalizerTest
{
    private int $passCount = 0;
    private int $failCount = 0;

    public function run(): void
    {
        echo "\n========== PURCHASE CONTENT CANONICALIZER TEST ==========\n\n";

        $this->testStableHashWithPaymentOrderAndDecimals();
        $this->testDifferentBusinessContentChangesHash();
        $this->testNullTreatmentsAndDeterministicLineOrder();

        echo "\n========== RESULT ==========\n";
        echo "PASSED: {$this->passCount}/" . ($this->passCount + $this->failCount) . "\n";
        echo "FAILED: {$this->failCount}/" . ($this->passCount + $this->failCount) . "\n";
        exit($this->failCount === 0 ? 0 : 1);
    }

    private function testStableHashWithPaymentOrderAndDecimals(): void
    {
        echo "TEST 1: payment order and decimal representation do not change hash... ";
        try {
            $document = ['orden' => 10, 'proveedor' => 5, 'establecimiento' => 2, 'valorTotal' => 100.0];
            $lines = [['idProducto' => 'P1', 'cantidadVendida' => 2.0, 'presioVenta' => 50]];
            $paymentsA = [
                ['idMedioDePago' => 2, 'valorPagado' => 40.000000],
                ['idMedioDePago' => 1, 'valorPagado' => 60],
            ];
            $paymentsB = [
                ['valorPagado' => '60.0', 'idMedioDePago' => 1],
                ['valorPagado' => '40', 'idMedioDePago' => 2],
            ];

            $hashA = PurchaseContentCanonicalizer::hash($document, $lines, $paymentsA);
            $hashB = PurchaseContentCanonicalizer::hash($document, $lines, $paymentsB);
            if ($hashA !== $hashB) {
                throw new RuntimeException('Equivalent payment order or decimal representation changed hash');
            }
            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (Throwable $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testDifferentBusinessContentChangesHash(): void
    {
        echo "TEST 2: business content changes hash... ";
        try {
            $base = ['orden' => 11, 'proveedor' => 5, 'valorTotal' => 100];
            $lineA = [['idProducto' => 'P1', 'cantidadVendida' => 1, 'presioVenta' => 100]];
            $lineB = [['idProducto' => 'P1', 'cantidadVendida' => 2, 'presioVenta' => 100]];

            $hashA = PurchaseContentCanonicalizer::hash($base, $lineA, [['idMedioDePago' => 1, 'valorPagado' => 100]]);
            $hashB = PurchaseContentCanonicalizer::hash($base, $lineB, [['idMedioDePago' => 1, 'valorPagado' => 100]]);
            if ($hashA === $hashB) {
                throw new RuntimeException('Quantity change did not change hash');
            }
            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (Throwable $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testNullTreatmentsAndDeterministicLineOrder(): void
    {
        echo "TEST 3: NULL and line order remain deterministic... ";
        try {
            $document = ['orden' => 12, 'proveedor' => null, 'establecimiento' => 3];
            $linesA = [
                ['idProducto' => 'P2', 'cantidadVendida' => 1, 'presioVenta' => 20, 'IVA' => null],
                ['idProducto' => 'P1', 'cantidadVendida' => 1, 'presioVenta' => 10, 'IVA' => 0],
            ];
            $linesB = array_reverse($linesA);

            $hashA = PurchaseContentCanonicalizer::hash($document, $linesA, []);
            $hashB = PurchaseContentCanonicalizer::hash($document, $linesB, []);
            if ($hashA !== $hashB) {
                throw new RuntimeException('Line order changed canonical hash');
            }
            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (Throwable $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }
}

(new PurchaseContentCanonicalizerTest())->run();
