<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityClone\Tests;

use Danilocgsilva\EntityClone\Data\Field;
use Danilocgsilva\EntityClone\Domain;
use Danilocgsilva\EntityClone\Entities\DatabaseAccess;
use Danilocgsilva\EntityClone\Exceptions\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DomainTest extends TestCase
{
    public function testGetFieldsFromTableMapsRowsToFields(): void
    {
        $row = [
            'Field' => 'id',
            'Type' => 'int',
            'Null' => 'NO',
            'Key' => 'PRI',
            'Default' => null,
            'Extra' => 'auto_increment',
            'Comment' => 'Primary key',
            'Collation' => null,
            'Privileges' => 'select,insert,update,references',
        ];
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->with();
        $statement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([$row]);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('prepare')
            ->with('SHOW FULL COLUMNS FROM users')
            ->willReturn($statement);

        $fields = (new Domain($pdo))->getFieldsFromTable('users');

        self::assertCount(1, $fields);
        self::assertInstanceOf(Field::class, $fields[0]);
        self::assertSame('id', $fields[0]->name);
        self::assertSame('int', $fields[0]->type);
        self::assertFalse($fields[0]->null);
        self::assertSame('PRI', $fields[0]->key);
        self::assertNull($fields[0]->default);
        self::assertSame('auto_increment', $fields[0]->extra);
    }

    public function testGetPdoFromDatabaseAccessIdReportsMissingRecord(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('find')
            ->with(DatabaseAccess::class, 42)
            ->willReturn(null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DatabaseAccess with id 42 not found');

        (new Domain($this->createStub(PDO::class)))->getPdoFromDatabaseAccessId(42, $entityManager);
    }

    public function testGetPdoFromDatabaseAccessIdRejectsMissingHost(): void
    {
        $databaseAccess = $this->databaseAccess('');
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('find')->willReturn($databaseAccess);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('database host is missing');

        (new Domain($this->createStub(PDO::class)))->getPdoFromDatabaseAccessId(42, $entityManager);
    }

    public function testGetEntryFromDatabaseAccessIdReturnsRowAsObject(): void
    {
        $expectedRow = (object) ['id' => 7, 'name' => 'Ada'];
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())
            ->method('execute')
            ->with([':id' => 7])
            ->willReturn(true);
        $statement->expects(self::once())
            ->method('fetch')
            ->with(PDO::FETCH_OBJ)
            ->willReturn($expectedRow);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('prepare')
            ->with('SELECT * FROM `app``data`.`user``records` WHERE `id` = :id LIMIT 1')
            ->willReturn($statement);

        $domain = new class($pdo) extends Domain {
            public function __construct(PDO $pdo)
            {
                parent::__construct($pdo);
                $this->testPdo = $pdo;
            }

            private PDO $testPdo;

            public function getPdoFromDatabaseAccessId(int $id, EntityManagerInterface $entityManager): PDO
            {
                return $this->testPdo;
            }
        };

        $row = $domain->getEntryFromDatabaseAccessId(
            42,
            'app`data',
            'user`records',
            7,
            $this->createStub(EntityManagerInterface::class)
        );

        self::assertSame($expectedRow, $row);
    }

    public function testGetEntryFromDatabaseAccessIdReportsMissingRow(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())
            ->method('execute')
            ->with([':id' => 9])
            ->willReturn(true);
        $statement->expects(self::once())->method('fetch')->with(PDO::FETCH_OBJ)->willReturn(false);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($statement);
        $domain = new class($pdo) extends Domain {
            public function __construct(PDO $pdo)
            {
                parent::__construct($pdo);
                $this->testPdo = $pdo;
            }

            private PDO $testPdo;

            public function getPdoFromDatabaseAccessId(int $id, EntityManagerInterface $entityManager): PDO
            {
                return $this->testPdo;
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Record with ID 9 not found in table app.users');

        $domain->getEntryFromDatabaseAccessId(
            42,
            'app',
            'users',
            9,
            $this->createStub(EntityManagerInterface::class)
        );
    }

    public function testListDatabasesCanFilterSystemDatabasesCaseInsensitively(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['app', 'MYSQL', 'information_schema', 'Reporting']);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('query')
            ->with('SHOW DATABASES')
            ->willReturn($statement);

        self::assertSame(['app', 'Reporting'], (new Domain($pdo))->listDatabases(true));
    }

    public function testListDatabasesKeepsSystemDatabasesByDefault(): void
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('fetchAll')->willReturn(['mysql', 'app']);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($statement);

        self::assertSame(['mysql', 'app'], (new Domain($pdo))->listDatabases());
    }

    public function testListDatabasesWrapsPdoErrors(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willThrowException(new PDOException('connection lost'));

        try {
            (new Domain($pdo))->listDatabases();
            self::fail('Expected database listing to fail.');
        } catch (Exception $exception) {
            self::assertSame('Failed to list databases: connection lost', $exception->getMessage());
        }
    }

    public function testCloneRecordSecureCopiesNonIdColumns(): void
    {
        $columnsStatement = $this->createMock(PDOStatement::class);
        $columnsStatement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['id', 'name', 'email']);
        $selectStatement = $this->createMock(PDOStatement::class);
        $selectStatement->expects(self::once())
            ->method('bindParam')
            ->with(':id', self::anything(), PDO::PARAM_INT)
            ->willReturn(true);
        $selectStatement->expects(self::once())
            ->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn(['id' => 7, 'name' => 'Ada', 'email' => 'ada@example.test']);
        $insertStatement = $this->createMock(PDOStatement::class);
        $insertStatement->expects(self::once())
            ->method('execute')
            ->with(['Ada', 'ada@example.test'])
            ->willReturn(true);

        $source = $this->createMock(PDO::class);
        $source->expects(self::once())
            ->method('query')
            ->with('SHOW COLUMNS FROM `users`')
            ->willReturn($columnsStatement);
        $source->expects(self::once())
            ->method('prepare')
            ->with('SELECT * FROM `users` WHERE id = :id LIMIT 1')
            ->willReturn($selectStatement);
        $target = $this->createMock(PDO::class);
        $targetColumnsStatement = $this->createMock(PDOStatement::class);
        $targetColumnsStatement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['id', 'name', 'email']);
        $target->expects(self::once())
            ->method('query')
            ->with('SHOW COLUMNS FROM `users`')
            ->willReturn($targetColumnsStatement);
        $target->expects(self::once())
            ->method('prepare')
            ->with('INSERT INTO `users` (name, email) VALUES (?, ?)')
            ->willReturn($insertStatement);

        self::assertSame('', (new Domain($source))->cloneRecordSecure(new Domain($target), 'users', 7));
    }

    public function testCloneRecordSecureCanCopyTheIdWhenRequested(): void
    {
        $columnsStatement = $this->createMock(PDOStatement::class);
        $columnsStatement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['id', 'name']);
        $selectStatement = $this->createMock(PDOStatement::class);
        $selectStatement->expects(self::once())
            ->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn(['id' => 7, 'name' => 'Ada']);
        $insertStatement = $this->createMock(PDOStatement::class);
        $insertStatement->expects(self::once())
            ->method('execute')
            ->with([7, 'Ada'])
            ->willReturn(true);

        $source = $this->createMock(PDO::class);
        $source->expects(self::once())
            ->method('query')
            ->with('SHOW COLUMNS FROM `users`')
            ->willReturn($columnsStatement);
        $source->expects(self::once())
            ->method('prepare')
            ->with('SELECT * FROM `users` WHERE id = :id LIMIT 1')
            ->willReturn($selectStatement);

        $targetColumnsStatement = $this->createMock(PDOStatement::class);
        $targetColumnsStatement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['id', 'name']);
        $target = $this->createMock(PDO::class);
        $target->expects(self::once())
            ->method('query')
            ->with('SHOW COLUMNS FROM `users`')
            ->willReturn($targetColumnsStatement);
        $target->expects(self::once())
            ->method('prepare')
            ->with('INSERT INTO `users` (id, name) VALUES (?, ?)')
            ->willReturn($insertStatement);

        self::assertSame(
            '',
            (new Domain($source))->cloneRecordSecure(new Domain($target), 'users', 7, true)
        );
    }

    public function testCloneRecordSecureOverridesRequestedFieldValuesOnly(): void
    {
        $columnsStatement = $this->createStub(PDOStatement::class);
        $columnsStatement->method('fetchAll')->willReturn(['id', 'name', 'action_id', 'change_type_id']);
        $selectStatement = $this->createStub(PDOStatement::class);
        $selectStatement->method('fetch')->willReturn([
            'id' => 7,
            'name' => 'Ada',
            'action_id' => 3,
            'change_type_id' => 1,
        ]);
        $source = $this->createStub(PDO::class);
        $source->method('query')->willReturn($columnsStatement);
        $source->method('prepare')->willReturn($selectStatement);

        $targetColumnsStatement = $this->createStub(PDOStatement::class);
        $targetColumnsStatement->method('fetchAll')->willReturn(['id', 'name', 'action_id', 'change_type_id']);
        $insertStatement = $this->createMock(PDOStatement::class);
        $insertStatement->expects(self::once())
            ->method('execute')
            ->with(['Ada', '12', '5'])
            ->willReturn(true);
        $target = $this->createStub(PDO::class);
        $target->method('query')->willReturn($targetColumnsStatement);
        $target->method('prepare')->willReturn($insertStatement);

        self::assertSame(
            '',
            (new Domain($source))->cloneRecordSecure(
                new Domain($target),
                'users',
                7,
                false,
                ['action_id' => '12', 'change_type_id' => '5']
            )
        );
    }

    public function testCloneRecordSecureThrowsCustomExceptionForMysqlForeignKeyViolation(): void
    {
        $columnsStatement = $this->createStub(PDOStatement::class);
        $columnsStatement->method('fetchAll')->willReturn(['id', 'name']);
        $selectStatement = $this->createStub(PDOStatement::class);
        $selectStatement->method('fetch')->willReturn(['id' => 7, 'name' => 'Ada']);
        $source = $this->createStub(PDO::class);
        $source->method('query')->willReturn($columnsStatement);
        $source->method('prepare')->willReturn($selectStatement);

        $targetColumnsStatement = $this->createStub(PDOStatement::class);
        $targetColumnsStatement->method('fetchAll')->willReturn(['id', 'name']);
        $pdoException = new PDOException(
            'SQLSTATE[23000]: Integrity constraint violation: 1452 '
            . 'Cannot add or update a child row: a foreign key constraint fails'
        );
        $insertStatement = $this->createStub(PDOStatement::class);
        $insertStatement->method('execute')->willThrowException($pdoException);
        $target = $this->createStub(PDO::class);
        $target->method('query')->willReturn($targetColumnsStatement);
        $target->method('prepare')->willReturn($insertStatement);

        try {
            (new Domain($source))->cloneRecordSecure(new Domain($target), 'users', 7);
            self::fail('Expected a foreign-key constraint violation exception.');
        } catch (ForeignKeyConstraintViolationException $exception) {
            self::assertSame($pdoException, $exception->getPrevious());
        }
    }

    public function testCloneRecordSecureCanTemporarilyDisableForeignKeys(): void
    {
        $columnsStatement = $this->createStub(PDOStatement::class);
        $columnsStatement->method('fetchAll')->willReturn(['id', 'name']);
        $selectStatement = $this->createStub(PDOStatement::class);
        $selectStatement->method('fetch')->willReturn(['id' => 7, 'name' => 'Ada']);
        $source = $this->createStub(PDO::class);
        $source->method('query')->willReturn($columnsStatement);
        $source->method('prepare')->willReturn($selectStatement);

        $targetColumnsStatement = $this->createStub(PDOStatement::class);
        $targetColumnsStatement->method('fetchAll')->willReturn(['id', 'name']);
        $foreignKeyChecksStatement = $this->createStub(PDOStatement::class);
        $foreignKeyChecksStatement->method('fetchColumn')->willReturn(1);
        $insertStatement = $this->createStub(PDOStatement::class);
        $insertStatement->method('execute')->willReturn(true);
        $execCalls = [];
        $target = $this->createStub(PDO::class);
        $target->method('query')->willReturnMap([
            ['SHOW COLUMNS FROM `users`', $targetColumnsStatement],
            ['SELECT @@SESSION.FOREIGN_KEY_CHECKS', $foreignKeyChecksStatement],
        ]);
        $target->method('prepare')->willReturn($insertStatement);
        $target->method('exec')->willReturnCallback(static function (string $sql) use (&$execCalls): int {
            $execCalls[] = $sql;
            return 0;
        });

        self::assertSame(
            '',
            (new Domain($source))->cloneRecordSecure(
                new Domain($target),
                'users',
                7,
                disableForeignKeys: true
            )
        );
        self::assertSame([
            'SET SESSION FOREIGN_KEY_CHECKS = 0',
            'SET SESSION FOREIGN_KEY_CHECKS = 1',
        ], $execCalls);
    }

    public function testCloneRecordSecureRestoresForeignKeysWhenInsertFails(): void
    {
        $columnsStatement = $this->createStub(PDOStatement::class);
        $columnsStatement->method('fetchAll')->willReturn(['id', 'name']);
        $selectStatement = $this->createStub(PDOStatement::class);
        $selectStatement->method('fetch')->willReturn(['id' => 7, 'name' => 'Ada']);
        $source = $this->createStub(PDO::class);
        $source->method('query')->willReturn($columnsStatement);
        $source->method('prepare')->willReturn($selectStatement);

        $targetColumnsStatement = $this->createStub(PDOStatement::class);
        $targetColumnsStatement->method('fetchAll')->willReturn(['id', 'name']);
        $foreignKeyChecksStatement = $this->createStub(PDOStatement::class);
        $foreignKeyChecksStatement->method('fetchColumn')->willReturn('0');
        $insertStatement = $this->createStub(PDOStatement::class);
        $insertStatement->method('execute')->willThrowException(new PDOException('insert failed'));
        $execCalls = [];
        $target = $this->createStub(PDO::class);
        $target->method('query')->willReturnMap([
            ['SHOW COLUMNS FROM `users`', $targetColumnsStatement],
            ['SELECT @@SESSION.FOREIGN_KEY_CHECKS', $foreignKeyChecksStatement],
        ]);
        $target->method('prepare')->willReturn($insertStatement);
        $target->method('exec')->willReturnCallback(static function (string $sql) use (&$execCalls): int {
            $execCalls[] = $sql;
            return 0;
        });

        try {
            (new Domain($source))->cloneRecordSecure(
                new Domain($target),
                'users',
                7,
                disableForeignKeys: true
            );
            self::fail('Expected the insert to fail.');
        } catch (Exception $exception) {
            self::assertSame('Database error: insert failed', $exception->getMessage());
        }

        self::assertSame([
            'SET SESSION FOREIGN_KEY_CHECKS = 0',
            'SET SESSION FOREIGN_KEY_CHECKS = 0',
        ], $execCalls);
    }

    public function testCloneRecordSecureOmitsFieldsMissingFromTarget(): void
    {
        $sourceColumnsStatement = $this->createMock(PDOStatement::class);
        $sourceColumnsStatement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['id', 'name', 'email']);
        $selectStatement = $this->createMock(PDOStatement::class);
        $selectStatement->expects(self::once())
            ->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn(['id' => 7, 'name' => 'Ada', 'email' => 'ada@example.test']);
        $insertStatement = $this->createMock(PDOStatement::class);
        $insertStatement->expects(self::once())
            ->method('execute')
            ->with(['Ada'])
            ->willReturn(true);

        $source = $this->createMock(PDO::class);
        $source->expects(self::once())
            ->method('query')
            ->with('SHOW COLUMNS FROM `users`')
            ->willReturn($sourceColumnsStatement);
        $source->expects(self::once())
            ->method('prepare')
            ->with('SELECT * FROM `users` WHERE id = :id LIMIT 1')
            ->willReturn($selectStatement);

        $targetColumnsStatement = $this->createMock(PDOStatement::class);
        $targetColumnsStatement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['id', 'name', 'phone']);
        $target = $this->createMock(PDO::class);
        $target->expects(self::once())
            ->method('query')
            ->with('SHOW COLUMNS FROM `users`')
            ->willReturn($targetColumnsStatement);
        $target->expects(self::once())
            ->method('prepare')
            ->with('INSERT INTO `users` (name) VALUES (?)')
            ->willReturn($insertStatement);

        self::assertSame(
            'Warning: Source fields missing from the target table were omitted: email',
            (new Domain($source))->cloneRecordSecure(new Domain($target), 'users', 7)
        );
    }

    public function testCloneRecordSecureRejectsEmptyTableName(): void
    {
        $pdo = $this->createStub(PDO::class);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Error cloning record: Table name cannot be empty');

        (new Domain($pdo))->cloneRecordSecure(new Domain($pdo), '', 1);
    }

    public function testCloneRecordSecureReportsMissingRecord(): void
    {
        $columnsStatement = $this->createMock(PDOStatement::class);
        $columnsStatement->expects(self::once())->method('fetchAll')->willReturn(['id', 'name']);
        $selectStatement = $this->createMock(PDOStatement::class);
        $selectStatement->expects(self::once())->method('fetch')->willReturn(false);
        $source = $this->createMock(PDO::class);
        $source->expects(self::once())->method('query')->willReturn($columnsStatement);
        $source->expects(self::once())->method('prepare')->willReturn($selectStatement);
        $target = $this->createStub(PDO::class);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Error cloning record: Record with ID 9 not found in table users');

        (new Domain($source))->cloneRecordSecure(new Domain($target), 'users', 9);
    }

    public function testSyncDatabasesUsesInjectedSourceAndTargetConnections(): void
    {
        $sourceStatement = $this->createMock(PDOStatement::class);
        $sourceStatement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['app', 'analytics']);
        $targetStatement = $this->createMock(PDOStatement::class);
        $targetStatement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['app']);
        $source = $this->createMock(PDO::class);
        $source->expects(self::once())->method('query')->with('SHOW DATABASES')->willReturn($sourceStatement);
        $target = $this->createMock(PDO::class);
        $target->expects(self::once())->method('query')->with('SHOW DATABASES')->willReturn($targetStatement);
        $target->expects(self::once())
            ->method('exec')
            ->with('CREATE DATABASE IF NOT EXISTS `analytics`')
            ->willReturn(0);

        self::assertSame([[
            'success' => true,
            'database' => 'analytics',
            'message' => '',
        ]], iterator_to_array((new Domain($source))->syncDatabasesBetweenConnections(new Domain($target))));
    }

    public function testListTablesSelectsDatabaseAndReturnsTableNames(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['users', 'orders']);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('exec')->with('USE `app`')->willReturn(0);
        $pdo->expects(self::once())->method('query')->with('SHOW TABLES')->willReturn($statement);

        self::assertSame(['users', 'orders'], (new Domain($pdo))->listTables('app'));
    }

    public function testGetCreateTableStatementAddsTerminator(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())
            ->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn(['Create Table' => 'CREATE TABLE `users` (`id` int)']);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('query')
            ->with('SHOW CREATE TABLE `users`')
            ->willReturn($statement);

        self::assertSame("CREATE TABLE `users` (`id` int);\n", (new Domain($pdo))->getCreateTableStatement('users'));
    }

    public function testGetCreateTableStatementReportsMissingDefinition(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('fetch')->willReturn(false);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($statement);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Error retrieving CREATE TABLE statement: Could not retrieve CREATE TABLE statement for table missing');

        (new Domain($pdo))->getCreateTableStatement('missing');
    }

    public function testTestPdoConnectionReturnsTrue(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('query')->with('SELECT 1')->willReturn($this->createStub(PDOStatement::class));

        self::assertTrue((new Domain($pdo))->testPdoConnection());
    }

    public function testTestPdoConnectionWrapsPdoErrors(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willThrowException(new PDOException('server unavailable'));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('PDO connection test failed: server unavailable');

        (new Domain($pdo))->testPdoConnection();
    }

    public function testGetTableForeignKeysExecutesParameterizedQuery(): void
    {
        $foreignKeys = [[
            'column_name' => 'owner_id',
            'referenced_database_name' => 'users_db',
            'referenced_table_name' => 'users',
            'referenced_column_name' => 'id',
        ]];
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())
            ->method('execute')
            ->with([':database_name' => 'app', ':table_name' => 'orders'])
            ->willReturn(true);
        $statement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn($foreignKeys);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('prepare')
            ->with(self::callback(
                static fn(string $query): bool =>
                    str_contains($query, 'k.REFERENCED_TABLE_SCHEMA as referenced_database_name')
                    && str_contains($query, 'k.TABLE_SCHEMA = :database_name')
            ))
            ->willReturn($statement);

        self::assertSame($foreignKeys, (new Domain($pdo))->getTableForeignKeys('app', 'orders'));
    }

    public function testCreateTableFromSourceUsesInjectedConnections(): void
    {
        $databaseExistsStatement = $this->createMock(PDOStatement::class);
        $databaseExistsStatement->expects(self::once())->method('execute')->willReturn(true);
        $databaseExistsStatement->expects(self::once())->method('fetch')->willReturn(['SCHEMA_NAME' => 'app']);
        $tableExistsStatement = $this->createMock(PDOStatement::class);
        $tableExistsStatement->expects(self::once())->method('execute')->willReturn(true);
        $tableExistsStatement->expects(self::once())->method('fetch')->willReturn(false);
        $target = $this->createMock(PDO::class);
        $target->expects(self::exactly(2))
            ->method('prepare')
            ->willReturnOnConsecutiveCalls($databaseExistsStatement, $tableExistsStatement);
        $target->expects(self::once())
            ->method('exec')
            ->with("USE `app`;\nCREATE TABLE `users` (`id` int);\n")
            ->willReturn(0);

        $sourceStatement = $this->createMock(PDOStatement::class);
        $sourceStatement->expects(self::once())
            ->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn(['Create Table' => 'CREATE TABLE `users` (`id` int)']);
        $source = $this->createMock(PDO::class);
        $source->expects(self::once())
            ->method('query')
            ->with('SHOW CREATE TABLE `users`')
            ->willReturn($sourceStatement);

        (new Domain($source))->createTableFromSource(new Domain($target), 'app', 'users');
    }

    public function testListDatabaseSizesSkipsSystemDatabasesAndYieldsFloatSizes(): void
    {
        $databasesStatement = $this->createMock(PDOStatement::class);
        $databasesStatement->expects(self::once())->method('fetchAll')->willReturn(['app', 'SYS']);
        $sizeStatement = $this->createMock(PDOStatement::class);
        $sizeStatement->expects(self::once())->method('execute')->with(['app'])->willReturn(true);
        $sizeStatement->expects(self::once())->method('fetchColumn')->willReturn('12.5');
        $pdo = $this->createMock(PDO::class);
        $pdo->method('query')->willReturn($databasesStatement);
        $pdo->expects(self::once())
            ->method('prepare')
            ->with(self::stringContains('FROM information_schema.tables'))
            ->willReturn($sizeStatement);

        self::assertSame([['database' => 'app', 'size' => 12.5]], iterator_to_array((new Domain($pdo))->listDatabaseSizes(true)));
    }

    public function testListTableSizesYieldsNamedRowsAsFloats(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())
            ->method('execute')
            ->with([':database_name' => 'app'])
            ->willReturn(true);
        $statement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                ['Table' => 'users', 'Size' => '42.5'],
                ['Table' => 'orders', 'Size' => '0'],
            ]);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('prepare')
            ->with(self::stringContains('table_schema = :database_name'))
            ->willReturn($statement);

        self::assertSame([
            ['table' => 'users', 'size' => 42.5],
            ['table' => 'orders', 'size' => 0.0],
        ], iterator_to_array((new Domain($pdo))->listTableSizes('app')));
    }

    public function testListTableEntryCountsCastsCountsToIntegers(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())
            ->method('execute')
            ->with([':database_name' => 'app'])
            ->willReturn(true);
        $statement->expects(self::once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([['Table' => 'users', 'Count' => '23']]);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($statement);

        self::assertSame([['table' => 'users', 'count' => 23]], iterator_to_array((new Domain($pdo))->listTableEntryCounts('app')));
    }

    private function databaseAccess(string $host): DatabaseAccess
    {
        return (new DatabaseAccess())
            ->setHost($host)
            ->setPort(3306)
            ->setDatabaseName('app')
            ->setUser('user')
            ->setPassword('password');
    }
}
