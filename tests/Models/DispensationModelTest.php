<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\DispensationModel;
use Core\SqlServerConnectionExecutor;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class DispensationModelTest extends TestCase
{
    /**
     * @dataProvider invalidFiltersProvider
     */
    public function testInvalidFiltersThrowException(array $filters, string $expectedMessage): void
    {
        $model = $this->makeModelWithReadDb(new DispensationFakePdo());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        $model->getDispensationData($filters);
    }

    public static function invalidFiltersProvider(): array
    {
        return [
            'Missing DisId' => [['Dispensa' => 'T38250701547'], 'DispensationModel requiere filtros para ambas columnas'],
            'Missing Dispensa' => [['DisId' => '87723098'], 'DispensationModel requiere filtros para ambas columnas'],
            'Snake case missing Dispensa' => [['dis_id' => '877'], 'DispensationModel requiere filtros para ambas columnas'],
            'Snake case missing DisId' => [['dis_det_nro' => 'T38250701547'], 'DispensationModel requiere filtros para ambas columnas'],
            'Unknown filter' => [['malicious_col' => 'x'], 'Filtro no permitido en DispensationModel: malicious_col'],
            'Empty filters' => [[], 'No se proporcionaron filtros para DispensationModel'],
        ];
    }

    public function testCombinedFiltersGenerateCorrectSQL(): void
    {
        $pdo = new DispensationFakePdo();
        $model = $this->makeModelWithReadDb($pdo);
        $pdo->nextResult = [
            ['DisId' => '877', 'NumeroFactura' => 'T38250701547'],
        ];

        $result = $model->getDispensationData([
            'dis_id' => '877',
            'dis_det_nro' => 'T38250701547',
        ]);

        $this->assertSame($pdo->nextResult, $result);
        $this->assertStringContainsString('facsec = :dis_id', $pdo->preparedSql);
        $this->assertStringContainsString('Dispensa = :dis_det_nro', $pdo->preparedSql);
        $this->assertStringContainsString('AND', $pdo->preparedSql);
        $this->assertSame('877', $pdo->statement->boundValues[':dis_id']);
        $this->assertSame('T38250701547', $pdo->statement->boundValues[':dis_det_nro']);
        $this->assertStringContainsString("WHEN NitSec = '2426' THEN Codigo_aut", $pdo->preparedSql);
        $this->assertStringContainsString("ELSE LEFT(Codigo_aut, CHARINDEX('-', Codigo_aut + '-') - 1)", $pdo->preparedSql);
        $this->assertStringContainsString("END AS CodigoProducto", $pdo->preparedSql);
        $this->assertStringContainsString('FROM vw_discolnet_dispensas v WITH (NOLOCK)', $pdo->preparedSql);
    }

    private function makeModelWithReadDb(DispensationFakePdo $pdo): DispensationModel
    {
        return new DispensationModel(new SqlServerConnectionExecutor(
            connector: static fn(string $name): PDO => $pdo,
            sleeper: static function (int $milliseconds): void {}
        ));
    }
}

final class DispensationFakePdo extends PDO
{
    public string $preparedSql = '';
    public array $nextResult = [];
    public DispensationFakePdoStatement $statement;

    public function __construct()
    {
        $this->statement = new DispensationFakePdoStatement();
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->preparedSql = $query;
        $this->statement = new DispensationFakePdoStatement();
        $this->statement->result = $this->nextResult;
        return $this->statement;
    }
}

final class DispensationFakePdoStatement extends PDOStatement
{
    public array $boundValues = [];
    public array $result = [];

    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        $this->boundValues[$param] = $var;
        return true;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->boundValues[$param] = $value;
        return true;
    }

    public function execute(?array $params = null): bool
    {
        if (is_array($params)) {
            foreach ($params as $key => $value) {
                $this->boundValues[$key] = $value;
            }
        }

        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->result;
    }

    public function closeCursor(): bool
    {
        return true;
    }
}
