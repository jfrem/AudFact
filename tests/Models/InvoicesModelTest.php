<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\InvoicesModel;
use Core\SqlServerConnectionExecutor;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class InvoicesModelTest extends TestCase
{
    public function testSearchInvoicesAlwaysUsesPagedRangeQuery(): void
    {
        $pdo = new FakePdo();
        $model = $this->makeModelWithReadDb($pdo);
        $pdo->nextResult = [['DisId' => '1']];

        $result = $model->searchInvoices([
            'facNitSec' => 2426,
            'dateFrom' => '2025-07-01',
            'dateTo' => '2025-07-01',
        ], 2, 50);

        $this->assertSame([['DisId' => '1']], $result);
        $this->assertSame([PDO::SQLSRV_ATTR_DIRECT_QUERY => true], $pdo->preparedOptions);
        $this->assertStringContainsString('INTO #DISP', $pdo->preparedSql);
        $this->assertStringContainsString('GROUP BY d.DisNitSec,dd.DisDetNro', $pdo->preparedSql);
        $this->assertStringContainsString('d.DisFecSol >= CAST(:dateFromD AS date) AND d.DisFecSol < DATEADD(day, 1, CAST(:dateToD AS date))', $pdo->preparedSql);
        $this->assertStringContainsString('ORDER BY s.fecha ASC, s.DisId ASC, s.Dispensa ASC', $pdo->preparedSql);
        $this->assertStringContainsString("where s.SopOk='1' and s.estSop='P'", $pdo->preparedSql);
        $this->assertStringContainsString('OFFSET :offset ROWS FETCH NEXT :pageSize ROWS ONLY', $pdo->preparedSql);
        
        $this->assertArrayHasKey(':dateFromD', $pdo->statement->boundValues);
        $this->assertArrayHasKey(':dateToD', $pdo->statement->boundValues);
        $this->assertArrayHasKey(':facNitSec', $pdo->statement->boundValues);
        $this->assertArrayHasKey(':offset', $pdo->statement->boundValues);
        $this->assertArrayHasKey(':pageSize', $pdo->statement->boundValues);
        
        $this->assertSame('2025-07-01', $pdo->statement->boundValues[':dateFromD']);
        $this->assertSame('2025-07-01', $pdo->statement->boundValues[':dateToD']);
        $this->assertSame('2426', $pdo->statement->boundValues[':facNitSec']);
        $this->assertSame(50, $pdo->statement->boundValues[':offset']);
        $this->assertSame(50, $pdo->statement->boundValues[':pageSize']);
        $this->assertSame(PDO::PARAM_STR, $pdo->statement->boundTypes[':facNitSec']);
        $this->assertSame(PDO::PARAM_STR, $pdo->statement->boundTypes[':dateFromD']);
        $this->assertSame(PDO::PARAM_STR, $pdo->statement->boundTypes[':dateToD']);
        $this->assertSame(PDO::PARAM_INT, $pdo->statement->boundTypes[':offset']);
        $this->assertSame(PDO::PARAM_INT, $pdo->statement->boundTypes[':pageSize']);
    }

    public function testCountInvoicesUsesSameCandidateFilters(): void
    {
        $pdo = new FakePdo();
        $model = $this->makeModelWithReadDb($pdo);
        $pdo->nextResult = [['total' => 7]];

        $total = $model->countInvoices([
            'facNitSec' => 2426,
            'dateFrom' => '2025-07-01',
            'dateTo' => '2025-07-30',
        ]);

        $this->assertSame(7, $total);
        $this->assertSame([PDO::SQLSRV_ATTR_DIRECT_QUERY => true], $pdo->preparedOptions);
        $this->assertStringContainsString('SELECT COUNT(1) AS total', $pdo->preparedSql);
        $this->assertStringContainsString('d.DisFecSol >= CAST(:dateFromD AS date) AND d.DisFecSol < DATEADD(day, 1, CAST(:dateToD AS date))', $pdo->preparedSql);
        $this->assertStringContainsString('GROUP BY d.DisNitSec,dd.DisDetNro', $pdo->preparedSql);

        $this->assertSame('2426', $pdo->statement->boundValues[':facNitSec']);
        $this->assertSame(PDO::PARAM_STR, $pdo->statement->boundTypes[':facNitSec']);
        $this->assertSame('2025-07-01', $pdo->statement->boundValues[':dateFromD']);
        $this->assertSame('2025-07-30', $pdo->statement->boundValues[':dateToD']);
    }

    public function testSearchInvoicesDateRangeUsesValidSqlServerCastNotStyle23(): void
    {
        $pdo = new FakePdo();
        $model = $this->makeModelWithReadDb($pdo);
        $pdo->nextResult = [];

        $model->searchInvoices([
            'facNitSec' => 2426,
            'dateFrom' => '2026-01-01',
            'dateTo' => '2026-01-31',
        ], 1, 50);

        $this->assertStringContainsString('CAST(:dateFromD AS date)', $pdo->preparedSql);
        $this->assertStringContainsString('DATEADD(day, 1, CAST(:dateToD AS date))', $pdo->preparedSql);
        $this->assertStringNotContainsString(', 23)', $pdo->preparedSql);
        $this->assertStringNotContainsString('CONVERT(datetime, :dateFromD', $pdo->preparedSql);
    }

    public function testGetInvoicesForAuditBatchUsesKeysetPagination(): void
    {
        $pdo = new FakePdo();
        $model = $this->makeModelWithReadDb($pdo);

        $model->getInvoicesForAuditBatch(2426, '2025-07-01', '2025-07-30', 50, [
            'date' => '2025-07-10T00:00:00',
            'disId' => '87723098',
            'dispensa' => 'T38250701547',
        ]);

        $this->assertStringContainsString('FROM (', $pdo->preparedSql);
        $this->assertStringContainsString('SELECT TOP (50)', $pdo->preparedSql);
        $this->assertStringContainsString('s.fecha > :cursorDate1', $pdo->preparedSql);
        $this->assertStringContainsString('ORDER BY s.fecha ASC, s.DisId ASC, s.Dispensa ASC', $pdo->preparedSql);
        $this->assertStringContainsString("where s.SopOk='1' and s.estSop = 'P'", $pdo->preparedSql);
        $this->assertSame('2426', $pdo->statement->boundValues[':facNitSec']);
        $this->assertSame(PDO::PARAM_STR, $pdo->statement->boundTypes[':facNitSec']);
        $this->assertSame('2025-07-10', $pdo->statement->boundValues[':dateFromD']);
        $this->assertSame('2025-07-10T00:00:00', $pdo->statement->boundValues[':cursorDate1']);
        $this->assertSame('2025-07-10T00:00:00', $pdo->statement->boundValues[':cursorDate2']);
        $this->assertSame('2025-07-10T00:00:00', $pdo->statement->boundValues[':cursorDate3']);
        $this->assertSame('87723098', $pdo->statement->boundValues[':cursorDisId1']);
        $this->assertSame('87723098', $pdo->statement->boundValues[':cursorDisId2']);
        $this->assertSame('T38250701547', $pdo->statement->boundValues[':cursorDispensa1']);
    }

    public function testGetInvoicesForAuditBatchWithoutCursorUsesOriginalDateFrom(): void
    {
        $pdo = new FakePdo();
        $model = $this->makeModelWithReadDb($pdo);

        $model->getInvoicesForAuditBatch(2426, '2025-07-01', '2025-07-30', 50, null);

        $this->assertSame('2025-07-01', $pdo->statement->boundValues[':dateFromD']);
        $this->assertSame('2025-07-30', $pdo->statement->boundValues[':dateToD']);
    }

    public function testSearchInvoicesExcludesBilledDispensationsByDisIdAndDisDetId(): void
    {
        $pdo = new FakePdo();
        $model = $this->makeModelWithReadDb($pdo);

        $model->searchInvoices([
            'facNitSec' => 2624,
            'dateFrom' => '2026-02-01',
            'dateTo' => '2026-02-28',
        ]);

        $this->assertStringContainsString('NOT EXISTS ( SELECT 1', $pdo->preparedSql);
        $this->assertStringContainsString('fx.DisId = dd.DisId AND fx.DisDetId = dd.DisDetId', $pdo->preparedSql);
        $this->assertStringContainsString('kx.FacSecRem = f.FacSec AND fx.FacEst = \'A\'AND tx.FueCod = \'FACT\'', $pdo->preparedSql);
    }

    public function testBatchQueryPassesQueryTimeoutAttributeToPrepare(): void
    {
        $pdo = new FakePdo();
        $model = $this->makeModelWithReadDb($pdo);

        $model->getInvoicesForAuditBatch(2426, '2025-07-01', '2025-07-30', 50, null, 'job-1', 300);
        $this->assertSame([
            PDO::SQLSRV_ATTR_DIRECT_QUERY => true,
            PDO::SQLSRV_ATTR_QUERY_TIMEOUT => 300,
        ], $pdo->preparedOptions);
        $this->assertSame('2426', $pdo->statement->boundValues[':facNitSec']);
        $this->assertSame(PDO::PARAM_STR, $pdo->statement->boundTypes[':facNitSec']);

        $model->getInvoicesForAuditBatch(2426, '2025-07-01', '2025-07-30', 50, null);
        $this->assertSame([PDO::SQLSRV_ATTR_DIRECT_QUERY => true], $pdo->preparedOptions);
        $this->assertSame('2426', $pdo->statement->boundValues[':facNitSec']);
        $this->assertSame(PDO::PARAM_STR, $pdo->statement->boundTypes[':facNitSec']);
    }

    public function testBatchLimitIsCappedAtFreezeLimit(): void
    {
        $pdo = new FakePdo();
        $model = $this->makeModelWithReadDb($pdo);

        $model->getInvoicesForAuditBatch(2426, '2025-07-01', '2025-07-30', 999999);

        $this->assertStringContainsString('SELECT TOP (50000)', $pdo->preparedSql);
    }

    private function makeModelWithReadDb(FakePdo $pdo): InvoicesModel
    {
        return new InvoicesModel(new SqlServerConnectionExecutor(
            connector: static fn(string $name): PDO => $pdo,
            sleeper: static function (int $milliseconds): void {}
        ));
    }
}

final class FakePdo extends PDO
{
    public string $preparedSql = '';
    public array $preparedOptions = [];
    public array $nextResult = [];
    public FakePdoStatement $statement;

    public function __construct()
    {
        $this->statement = new FakePdoStatement();
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->preparedSql = $query;
        $this->preparedOptions = $options;
        $this->statement = new FakePdoStatement();
        $this->statement->result = $this->nextResult;
        return $this->statement;
    }
}

final class FakePdoStatement extends PDOStatement
{
    public array $boundValues = [];
    public array $boundTypes = [];
    public array $result = [];

    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        $this->boundValues[$param] = $var;
        $this->boundTypes[$param] = $type;
        return true;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->boundValues[$param] = $value;
        $this->boundTypes[$param] = $type;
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

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->result[0] ?? false;
    }

    public function closeCursor(): bool
    {
        return true;
    }
}
