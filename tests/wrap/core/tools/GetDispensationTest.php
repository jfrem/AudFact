<?php

declare(strict_types=1);

namespace Tests\wrap\core\tools;

use App\wrap\core\ApiClient;
use App\wrap\core\tools\GetDispensation;
use PHPUnit\Framework\TestCase;

final class GetDispensationTest extends TestCase
{
    public function testRejectsMissingDisDetNro(): void
    {
        $result = (new GetDispensation())->execute([]);

        $this->assertSame(['success' => false, 'status' => 400, 'error' => 'DisDetNro es requerido'], $result);
    }

    public function testRejectsInvoiceIdAliasWithoutCallingApi(): void
    {
        $result = (new GetDispensation())->execute(['invoiceId' => 'T38250701547']);

        $this->assertSame(['success' => false, 'status' => 400, 'error' => 'DisDetNro es requerido'], $result);
    }

    public function testExecutesPostLookupOnDispensationEndpoint(): void
    {
        $client = $this->createMock(ApiClient::class);
        $expected = ['success' => true, 'status' => 200, 'body' => ['data' => ['FacNro' => 'U90261100137']]];

        $client->expects($this->once())
            ->method('post')
            ->with('/dispensation', ['DisDetNro' => 'U90261100137'])
            ->willReturn($expected);

        $result = (new GetDispensation($client))->execute(['DisDetNro' => ' U90261100137 ']);

        $this->assertSame($expected, $result);
    }

    public function testPassesOptionalDisIdWhenProvided(): void
    {
        $client = $this->createMock(ApiClient::class);
        $expected = ['success' => true, 'status' => 200, 'body' => ['data' => []]];

        $client->expects($this->once())
            ->method('post')
            ->with('/dispensation', ['DisDetNro' => 'U90261100137', 'DisId' => 'DIS-123'])
            ->willReturn($expected);

        $result = (new GetDispensation($client))->execute(['DisDetNro' => 'U90261100137', 'DisId' => ' DIS-123 ']);

        $this->assertSame($expected, $result);
    }
}
