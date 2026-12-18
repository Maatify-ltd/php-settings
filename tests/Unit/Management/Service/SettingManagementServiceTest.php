<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Management\Service;

use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\DTO\SettingListItemDTO;
use Maatify\Settings\Exception\SettingsExceptionInterface;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Exception\SettingsNotFoundException;
use Maatify\Settings\Exception\SettingsStorageException;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Management\Service\SettingManagementService;
use Maatify\Settings\Management\Service\SettingValueTypeProviderInterface;
use Maatify\Settings\Repository\GuardedSettingCommandRepositoryInterface;
use Maatify\Settings\Repository\SettingCommandRepositoryInterface;
use Maatify\Settings\Repository\SettingQueryRepositoryInterface;
use PDOException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SettingManagementServiceTest extends TestCase
{
    /** @var SettingQueryRepositoryInterface&MockObject */
    private SettingQueryRepositoryInterface $queryRepo;
    /** @var SettingCommandRepositoryInterface&MockObject */
    private SettingCommandRepositoryInterface $commandRepo;
    private SettingManagementService $service;

    protected function setUp(): void
    {
        $this->queryRepo = $this->createMock(SettingQueryRepositoryInterface::class);
        $this->commandRepo = $this->createMock(SettingCommandRepositoryInterface::class);
        $this->service = new SettingManagementService($this->commandRepo, $this->queryRepo);
    }

    public function testGetByKeySuccess(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'maintenance',
            settingValue: '0',
            valueType: 'bool',
            isAdminEditable: true,
            adminNote: 'Note',
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('maintenance')->willReturn($dto);

        $result = $this->service->getByKey('maintenance');

        self::assertSame($dto, $result);
    }

    public function testGetByKeyNotFound(): void
    {
        $this->queryRepo->method('findByKey')->with('unknown')->willReturn(null);

        $this->expectException(SettingsNotFoundException::class);
        $this->expectExceptionMessage('Setting with key [unknown] not found.');

        $this->service->getByKey('unknown');
    }

    public function testUpdateValueSuccess(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'maintenance',
            settingValue: '0',
            valueType: 'bool',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('maintenance')->willReturn($dto);

        $command = new UpdateSettingValueCommand('maintenance', '1');
        $this->commandRepo
            ->expects(self::once())
            ->method('updateValue')
            ->with($command)
            ->willReturn(true);

        $this->service->updateValue($command);
    }

    public function testUpdateValueNotEditable(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'system_id',
            settingValue: '123',
            valueType: 'int',
            isAdminEditable: false,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('system_id')->willReturn($dto);

        $this->expectException(SettingsInvalidArgumentException::class);
        $this->expectExceptionMessage('Setting key [system_id] is not editable from admin UI.');

        $command = new UpdateSettingValueCommand('system_id', '456');
        $this->service->updateValue($command);
    }

    public function testUpdateValueNotFound(): void
    {
        $this->queryRepo->method('findByKey')->with('unknown')->willReturn(null);

        $this->expectException(SettingsNotFoundException::class);

        $command = new UpdateSettingValueCommand('unknown', '1');
        $this->service->updateValue($command);
    }

    public function testUpdateValueRepositoryFails(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'maintenance',
            settingValue: '0',
            valueType: 'bool',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('maintenance')->willReturn($dto);
        $this->commandRepo->method('updateValue')->willReturn(false);

        $this->expectException(SettingsNotFoundException::class);

        $command = new UpdateSettingValueCommand('maintenance', '1');
        $this->service->updateValue($command);
    }

    public function testList(): void
    {
        $item = new SettingListItemDTO(1, 'maintenance', '0', 'bool', true, null, '2026-05-11 10:00:00');
        $result = [
            'data' => [$item],
            'pagination' => [
                'page' => 1,
                'per_page' => 20,
                'total' => 1,
                'filtered' => 1,
            ],
        ];

        $this->queryRepo->method('list')->willReturn($result);

        $actual = $this->service->list(1, 20, null, []);

        self::assertSame($result, $actual);
    }

    public function testListAsKeyValue(): void
    {
        $expected = [
            'maintenance' => '0',
            'page_size' => '1',
        ];

        $this->queryRepo->method('listAsKeyValue')->willReturn($expected);

        $result = $this->service->listAsKeyValue();

        self::assertSame($expected, $result);
    }

    public function testUpdateValueBoolValidationSuccess(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'maintenance',
            settingValue: '0',
            valueType: 'bool',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('maintenance')->willReturn($dto);
        $this->commandRepo->expects(self::once())->method('updateValue')->willReturn(true);

        $command = new UpdateSettingValueCommand('maintenance', '1');
        $this->service->updateValue($command);
    }

    public function testUpdateValueBoolValidationFails(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'maintenance',
            settingValue: '0',
            valueType: 'bool',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('maintenance')->willReturn($dto);

        $this->expectException(SettingsInvalidArgumentException::class);

        $command = new UpdateSettingValueCommand('maintenance', 'invalid');
        $this->service->updateValue($command);
    }

    public function testUpdateValueIntValidationSuccess(): void
    {
        $dto = new SettingDTO(
            id: 2,
            settingKey: 'page_size',
            settingValue: '1',
            valueType: 'int',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('page_size')->willReturn($dto);
        $this->commandRepo->expects(self::once())->method('updateValue')->willReturn(true);

        $command = new UpdateSettingValueCommand('page_size', '42');
        $this->service->updateValue($command);
    }

    public function testUpdateValueIntValidationFails(): void
    {
        $dto = new SettingDTO(
            id: 2,
            settingKey: 'page_size',
            settingValue: '1',
            valueType: 'int',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('page_size')->willReturn($dto);

        $this->expectException(SettingsInvalidArgumentException::class);

        $command = new UpdateSettingValueCommand('page_size', 'abc');
        $this->service->updateValue($command);
    }

    public function testUpdateValueStringNoValidation(): void
    {
        $dto = new SettingDTO(
            id: 3,
            settingKey: 'app_name',
            settingValue: 'App',
            valueType: 'string',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('app_name')->willReturn($dto);
        $this->commandRepo->expects(self::once())->method('updateValue')->willReturn(true);

        $command = new UpdateSettingValueCommand('app_name', 'any value');
        $this->service->updateValue($command);
    }

    public function testGuardedRepositoryDispatchesWithoutCallingQueryRepositoryAndValidatesOnce(): void
    {
        $lockedDto = new SettingDTO(
            id: 10,
            settingKey: 'maintenance',
            settingValue: '0',
            valueType: 'bool',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $queryRepo = $this->createMock(SettingQueryRepositoryInterface::class);
        $queryRepo->expects(self::never())->method('findByKey');

        $validationCalls = 0;
        $provider = new class ($validationCalls) implements SettingValueTypeProviderInterface {
            public function __construct(private int &$calls) {}

            public function all(): array
            {
                return ['bool'];
            }

            public function isValid(string $type): bool
            {
                return $type === 'bool';
            }

            public function label(string $type): string
            {
                return 'Boolean';
            }

            public function validate(string $value, string $type): void
            {
                $this->calls++;
                if ($value !== '0' && $value !== '1') {
                    throw SettingsInvalidArgumentException::invalidValueForType($value, $type);
                }
            }
        };

        $commandRepo = new class ($lockedDto) implements GuardedSettingCommandRepositoryInterface {
            public bool $wrote = false;
            public bool $legacyUpdateCalled = false;

            public function __construct(private readonly ?SettingDTO $locked) {}

            public function updateValue(UpdateSettingValueCommand $command): bool
            {
                $this->legacyUpdateCalled = true;

                return true;
            }

            public function updateValueGuarded(UpdateSettingValueCommand $command, callable $validate): bool
            {
                if ($this->locked === null) {
                    return false;
                }

                $validate($this->locked);
                $this->wrote = true;

                return true;
            }
        };

        $service = new SettingManagementService($commandRepo, $queryRepo, $provider);
        $service->updateValue(new UpdateSettingValueCommand('maintenance', '1'));

        self::assertTrue($commandRepo->wrote);
        self::assertFalse($commandRepo->legacyUpdateCalled);
        self::assertSame(1, $validationCalls);
    }

    public function testGuardedRepositoryMissingKeyThrowsNotFoundWithoutInvokingValidation(): void
    {
        $queryRepo = $this->createMock(SettingQueryRepositoryInterface::class);
        $queryRepo->expects(self::never())->method('findByKey');

        $provider = $this->createMock(SettingValueTypeProviderInterface::class);
        $provider->expects(self::never())->method('validate');

        $commandRepo = new class implements GuardedSettingCommandRepositoryInterface {
            public function updateValue(UpdateSettingValueCommand $command): bool
            {
                return false;
            }

            public function updateValueGuarded(UpdateSettingValueCommand $command, callable $validate): bool
            {
                return false;
            }
        };

        $service = new SettingManagementService($commandRepo, $queryRepo, $provider);

        $this->expectException(SettingsNotFoundException::class);
        $this->expectExceptionMessage('Setting with key [missing] not found.');

        $service->updateValue(new UpdateSettingValueCommand('missing', '1'));
    }

    public function testGuardedRepositoryNotEditableRejectsBeforeTypeValidationAndDoesNotWrite(): void
    {
        $lockedDto = new SettingDTO(1, 'locked', '0', 'int', false, null, '2026-05-11 10:00:00', '2026-05-11 10:00:00');
        $queryRepo = $this->createMock(SettingQueryRepositoryInterface::class);
        $queryRepo->expects(self::never())->method('findByKey');

        $provider = $this->createMock(SettingValueTypeProviderInterface::class);
        $provider->expects(self::never())->method('validate');

        $commandRepo = new class ($lockedDto) implements GuardedSettingCommandRepositoryInterface {
            public bool $wrote = false;

            public function __construct(private readonly SettingDTO $locked) {}

            public function updateValue(UpdateSettingValueCommand $command): bool
            {
                return true;
            }

            public function updateValueGuarded(UpdateSettingValueCommand $command, callable $validate): bool
            {
                $validate($this->locked);
                $this->wrote = true;

                return true;
            }
        };

        $service = new SettingManagementService($commandRepo, $queryRepo, $provider);

        try {
            $service->updateValue(new UpdateSettingValueCommand('locked', 'not-an-int'));
            self::fail('Expected SettingsInvalidArgumentException.');
        } catch (SettingsInvalidArgumentException $exception) {
            self::assertStringContainsString('not editable', $exception->getMessage());
            self::assertFalse($commandRepo->wrote);
        }
    }

    public function testGuardedRepositoryInvalidValueRejectsWithoutWritingAndPreservesCustomProviderThrowable(): void
    {
        $lockedDto = new SettingDTO(1, 'custom', 'a', 'custom', true, null, '2026-05-11 10:00:00', '2026-05-11 10:00:00');
        $queryRepo = $this->createMock(SettingQueryRepositoryInterface::class);
        $queryRepo->expects(self::never())->method('findByKey');

        $customThrowable = new RuntimeException('custom provider rejection');
        $provider = $this->createMock(SettingValueTypeProviderInterface::class);
        $provider->expects(self::once())->method('validate')->with('bad', 'custom')->willThrowException($customThrowable);

        $commandRepo = new class ($lockedDto) implements GuardedSettingCommandRepositoryInterface {
            public bool $wrote = false;

            public function __construct(private readonly SettingDTO $locked) {}

            public function updateValue(UpdateSettingValueCommand $command): bool
            {
                return true;
            }

            public function updateValueGuarded(UpdateSettingValueCommand $command, callable $validate): bool
            {
                $validate($this->locked);
                $this->wrote = true;

                return true;
            }
        };

        $service = new SettingManagementService($commandRepo, $queryRepo, $provider);

        try {
            $service->updateValue(new UpdateSettingValueCommand('custom', 'bad'));
            self::fail('Expected custom provider throwable.');
        } catch (RuntimeException $caught) {
            self::assertSame($customThrowable, $caught);
            self::assertNotInstanceOf(SettingsExceptionInterface::class, $caught);
            self::assertFalse($commandRepo->wrote);
        }
    }

    public function testGuardedRepositoryCustomProviderSettingsInvalidArgumentExceptionPreservesIdentityAndMarker(): void
    {
        $lockedDto = new SettingDTO(1, 'custom', 'a', 'custom', true, null, '2026-05-11 10:00:00', '2026-05-11 10:00:00');
        $queryRepo = $this->createMock(SettingQueryRepositoryInterface::class);
        $queryRepo->expects(self::never())->method('findByKey');

        $expected = SettingsInvalidArgumentException::invalidValueForType('bad', 'custom');
        $provider = $this->createMock(SettingValueTypeProviderInterface::class);
        $provider->expects(self::once())->method('validate')->with('bad', 'custom')->willThrowException($expected);

        $commandRepo = new class ($lockedDto) implements GuardedSettingCommandRepositoryInterface {
            public bool $wrote = false;

            public function __construct(private readonly SettingDTO $locked) {}

            public function updateValue(UpdateSettingValueCommand $command): bool
            {
                return true;
            }

            public function updateValueGuarded(UpdateSettingValueCommand $command, callable $validate): bool
            {
                $validate($this->locked);
                $this->wrote = true;

                return true;
            }
        };

        $service = new SettingManagementService($commandRepo, $queryRepo, $provider);

        try {
            $service->updateValue(new UpdateSettingValueCommand('custom', 'bad'));
            self::fail('Expected SettingsInvalidArgumentException.');
        } catch (SettingsInvalidArgumentException $caught) {
            self::assertSame($expected, $caught);
            self::assertInstanceOf(SettingsExceptionInterface::class, $caught);
            self::assertFalse($commandRepo->wrote);
        }
    }

    public function testGuardedRepositoryStorageAndDriverFailuresPropagateUnchangedNeverAsNotFound(): void
    {
        $failures = [
            SettingsStorageException::writeStatementFailed('updateValueGuarded', 'lockRead:execute'),
            new PDOException('driver failure'),
            new TransactionExecutionException('shared transaction failure'),
        ];

        foreach ($failures as $expected) {
            $queryRepo = $this->createMock(SettingQueryRepositoryInterface::class);
            $commandRepo = new class ($expected) implements GuardedSettingCommandRepositoryInterface {
                public function __construct(private readonly \Throwable $failure) {}

                public function updateValue(UpdateSettingValueCommand $command): bool
                {
                    throw $this->failure;
                }

                public function updateValueGuarded(UpdateSettingValueCommand $command, callable $validate): bool
                {
                    throw $this->failure;
                }
            };

            $service = new SettingManagementService($commandRepo, $queryRepo);

            try {
                $service->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
                self::fail('Expected failure to propagate.');
            } catch (\Throwable $caught) {
                self::assertSame($expected, $caught);
            }
        }
    }
}
