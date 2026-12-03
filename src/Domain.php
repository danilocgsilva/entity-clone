<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityClone;

use Danilocgsilva\EntityClone\Data\Field;
use PDO;
use Danilocgsilva\EntityClone\Entities\DatabaseAccess;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Exception;
use PDOException;
use Danilocgsilva\EntityClone\Helpers;
use Generator;
use Danilocgsilva\EntityClone\Exceptions\{
    ForeignKeyConstraintViolationException,
    MissingTargetDatabase,
    TargetTableAlreadyExists
};

class Domain
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return Field[]
     */
    public function getFieldsFromTable(string $tableName): array
    {
        $sql = "SHOW FULL COLUMNS FROM {$tableName}";
        $sth = $this->pdo->prepare($sql);
        $sth->execute();
        return array_map(fn($row) => Field::fromRow($row), $sth->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param DatabaseAccess $databaseAccess
     * @return PDO
     */
    public function createPdoFromDatabaseConnectionEntity(DatabaseAccess $databaseAccess): PDO
    {
        $dsn = "mysql:host={$databaseAccess->getHost()};port={$databaseAccess->getPort()};dbname={$databaseAccess->getDatabaseName()}";

        return new PDO(
            $dsn,
            $databaseAccess->getUser(),
            $databaseAccess->getPassword(),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    }

    /**
     * Compares databases between two DatabaseAccess entities and creates 
     * missing databases from the first entity in the second entity
     *
     * @param Domain $targetDomain
     * @return Generator<array{success: bool, database: string, message: string}>
     * @throws Exception
     */
    public function syncDatabasesBetweenConnections(Domain $targetDomain): Generator
    {
        try {
            $sourceDatabases = $this->listDatabases(true);
            $targetDatabases = $targetDomain->listDatabases(true);

            $missingDatabases = array_diff($sourceDatabases, $targetDatabases);

            foreach ($missingDatabases as $databaseName) {
                $result = [
                    'success' => false,
                    'database' => $databaseName,
                    'message' => ''
                ];

                try {
                    $createSql = "CREATE DATABASE IF NOT EXISTS `$databaseName`";
                    $targetDomain->pdo->exec($createSql);
                    $result['success'] = true;
                    $result['message'] = '';
                } catch (Exception $e) {
                    $result['message'] = $e->getMessage();
                }

                yield $result;
            }
        } catch (Exception $e) {
            throw new Exception("Error synchronizing databases between connections: " . $e->getMessage());
        }
    }

    /**
     * @param int $id
     * @param EntityManagerInterface $entityManager
     * @return PDO
     * @throws RuntimeException
     */
    public function getPdoFromDatabaseAccessId(int $id, EntityManagerInterface $entityManager): PDO
    {
        $databaseAccess = $entityManager->find(DatabaseAccess::class, $id);
        if (!$databaseAccess) {
            throw new RuntimeException("DatabaseAccess with id {$id} not found");
        }

        if (!$databaseAccess->getHost()) {
            throw new RuntimeException("Incomplete database access configuration for id {$id}: database host is missing at the register.");
        }

        return $this->createPdoFromDatabaseConnectionEntity($databaseAccess);
    }

    public function getEntryFromDatabaseAccessId(
        int $connectionId,
        string $databaseName,
        string $tableName,
        int $entryId,
        EntityManagerInterface $entityManager
    ): object {
        if ($databaseName === '' || $tableName === '') {
            throw new RuntimeException('Database name and table name cannot be empty');
        }

        $pdo = $this->getPdoFromDatabaseAccessId($connectionId, $entityManager);
        $quotedDatabaseName = str_replace('`', '``', $databaseName);
        $quotedTableName = str_replace('`', '``', $tableName);
        $sql = "SELECT * FROM `{$quotedDatabaseName}`.`{$quotedTableName}` WHERE `id` = :id LIMIT 1";
        $statement = $pdo->prepare($sql);
        $statement->execute([':id' => $entryId]);

        $row = $statement->fetch(PDO::FETCH_OBJ);
        if ($row === false) {
            throw new RuntimeException(
                "Record with ID {$entryId} not found in table {$databaseName}.{$tableName}"
            );
        }

        return $row;
    }

    /**
     * Lists all databases available in the MySQL server connection
     *
     * @param bool $ignoreSystemDatabases
     * @return string[]
     * @throws Exception
     */
    public function listDatabases(bool $ignoreSystemDatabases = false): array
    {
        try {
            $sql = "SHOW DATABASES";
            $stmt = $this->pdo->query($sql);
            $databases = $stmt->fetchAll(PDO::FETCH_COLUMN);

            if ($ignoreSystemDatabases) {
                $ignoreDatabases = ['information_schema', 'mysql', 'performance_schema', 'sys'];

                $filteredDatabases = array_filter($databases, function ($database) use ($ignoreDatabases) {
                    return !in_array(strtolower($database), array_map('strtolower', $ignoreDatabases));
                });

                $databases = $filteredDatabases;
            }

            return array_values(array_map('strval', $databases));
        } catch (PDOException $e) {
            throw new Exception("Failed to list databases: " . $e->getMessage());
        } catch (Exception $e) {
            throw new Exception("Error listing databases: " . $e->getMessage());
        }
    }
    
    /**
     * @param Domain $targetDomain
     * @param string $tableName
     * @param int $id
     * @param array<string, string> $fieldValues
     * @param bool $disableForeignKeys
     * @return string Warning message when source fields are omitted; empty on success
     * @throws Exception
     */
    public function cloneRecordSecure(
        Domain $targetDomain,
        string $tableName,
        int $id,
        bool $cloneId = false,
        array $fieldValues = [],
        bool $disableForeignKeys = false
    ): string
    {
        try {
            if (empty($tableName)) {
                throw new Exception("Table name cannot be empty");
            }

            $columnsSql = "SHOW COLUMNS FROM `$tableName`";
            $columnsStmt = $this->pdo->query($columnsSql);
            $columns = $columnsStmt->fetchAll(PDO::FETCH_COLUMN);

            if (empty($columns)) {
                throw new Exception("No columns found in table {$tableName}");
            }

            $selectSql = "SELECT * FROM `$tableName` WHERE id = :id LIMIT 1";
            $selectStmt = $this->pdo->prepare($selectSql);
            $selectStmt->bindParam(':id', $id, PDO::PARAM_INT);
            $selectStmt->execute();

            $record = $selectStmt->fetch(PDO::FETCH_ASSOC);

            if (!$record) {
                throw new Exception("Record with ID {$id} not found in table {$tableName}");
            }

            $targetColumnsSql = "SHOW COLUMNS FROM `$tableName`";
            $targetColumnsStmt = $targetDomain->pdo->query($targetColumnsSql);
            $targetColumns = $targetColumnsStmt->fetchAll(PDO::FETCH_COLUMN);

            foreach ($fieldValues as $field => $value) {
                if (!in_array($field, $columns, true)) {
                    throw new Exception("Cannot override field '{$field}' because it does not exist in the source table.");
                }
                if (!in_array($field, $targetColumns, true)) {
                    throw new Exception("Cannot override field '{$field}' because it does not exist in the target table.");
                }
            }

            $insert = $this->buildInsertStatement($tableName, $columns, $targetColumns, $cloneId, $fieldValues);
            $columnNames = $insert['columnNames'];
            $missingColumns = $insert['missingColumns'];
            $insertStmt = $targetDomain->pdo->prepare($insert['sql']);

            $insertValues = [];
            foreach ($columnNames as $columnName) {
                $insertValues[] = array_key_exists($columnName, $fieldValues)
                    ? $fieldValues[$columnName]
                    : $record[$columnName];
            }

            $foreignKeyChecks = null;
            if ($disableForeignKeys) {
                $foreignKeyChecksStatement = $targetDomain->pdo->query(
                    'SELECT @@SESSION.FOREIGN_KEY_CHECKS'
                );
                $foreignKeyChecks = $foreignKeyChecksStatement->fetchColumn();
                if (!in_array($foreignKeyChecks, [0, 1, '0', '1'], true)) {
                    throw new Exception('Unable to determine the target connection foreign-key setting.');
                }

                $targetDomain->pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
            }

            try {
                $result = $insertStmt->execute($insertValues);
            } finally {
                if ($disableForeignKeys) {
                    $targetDomain->pdo->exec(
                        'SET SESSION FOREIGN_KEY_CHECKS = ' . (int) $foreignKeyChecks
                    );
                }
            }

            if ($result) {
                return empty($missingColumns)
                    ? ''
                    : 'Warning: Source fields missing from the target table were omitted: ' . implode(', ', $missingColumns);
            } else {
                throw new Exception("Failed to insert record into target database");
            }
        } catch (PDOException $e) {
            if ($this->isMysqlForeignKeyConstraintViolation($e)) {
                throw new ForeignKeyConstraintViolationException($e);
            }

            throw new Exception("Database error: " . $e->getMessage());
        } catch (Exception $e) {
            throw new Exception("Error cloning record: " . $e->getMessage());
        }
    }

    private function isMysqlForeignKeyConstraintViolation(PDOException $exception): bool
    {
        if (isset($exception->errorInfo[0], $exception->errorInfo[1])
            && $exception->errorInfo[0] === '23000'
            && in_array((int) $exception->errorInfo[1], [1451, 1452], true)
        ) {
            return true;
        }

        return preg_match(
            '/SQLSTATE\[23000\]:\s*Integrity constraint violation:\s*(?:1451|1452)\b/i',
            $exception->getMessage()
        ) === 1;
    }

    /**
     * @param string[] $sourceColumns
     * @param string[] $targetColumns
     * @return array{sql: string, columnNames: string[], missingColumns: string[]}
     */
    private function buildInsertStatement(
        string $tableName,
        array $sourceColumns,
        array $targetColumns,
        bool $cloneId = false,
        array $fieldValues = []
    ): array
    {
        $sourceColumnNames = $cloneId || array_key_exists('id', $fieldValues)
            ? $sourceColumns
            : array_values(array_diff($sourceColumns, ['id']));
        $missingColumns = array_values(array_diff($sourceColumnNames, $targetColumns));
        $columnNames = array_values(array_intersect($sourceColumnNames, $targetColumns));
        $placeholders = implode(', ', array_fill(0, count($columnNames), '?'));

        $sql = count($columnNames) > 0
            ? "INSERT INTO `$tableName` (" . implode(', ', $columnNames) . ") VALUES ($placeholders)"
            : "INSERT INTO `$tableName` () VALUES ()";

        return [
            'sql' => $sql,
            'columnNames' => $columnNames,
            'missingColumns' => $missingColumns,
        ];
    }

    /**
     * @param string $databaseName
     * @return string[]
     * @throws Exception
     */
    public function listTables(string $databaseName): array
    {
        try {
            $this->pdo->exec("USE `$databaseName`");

            $sql = "SHOW TABLES";
            $stmt = $this->pdo->query($sql);
            $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

            return array_map('strval', $tables);
        } catch (PDOException $e) {
            throw new Exception("Failed to list tables: " . $e->getMessage());
        } catch (Exception $e) {
            throw new Exception("Error listing tables: " . $e->getMessage());
        }
    }

    /**
     * Prints the SHOW CREATE TABLE statement for a given table
     *
     * @param string $tableName
     * @return string
     * @throws Exception
     */
    public function getCreateTableStatement(string $tableName): string
    {
        try {
            $sql = "SHOW CREATE TABLE `$tableName`";
            $stmt = $this->pdo->query($sql);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($result && isset($result['Create Table'])) {
                return $result['Create Table'] . ";\n";
            } else {
                throw new Exception("Could not retrieve CREATE TABLE statement for table {$tableName}");
            }
        } catch (PDOException $e) {
            throw new Exception("Database error while retrieving CREATE TABLE statement: " . $e->getMessage());
        } catch (Exception $e) {
            throw new Exception("Error retrieving CREATE TABLE statement: " . $e->getMessage());
        }
    }

    /**
     * Tests if the PDO connection is working properly
     *
     * @return bool
     * @throws Exception
     */
    public function testPdoConnection(): bool
    {
        try {
            $this->pdo->query('SELECT 1');
            return true;
        } catch (PDOException $e) {
            throw new Exception("PDO connection test failed: " . $e->getMessage());
        } catch (Exception $e) {
            throw new Exception("Error testing PDO connection: " . $e->getMessage());
        }
    }

    /**
     * @param string $databaseName
     * @param string $tableName
     * @return array
     */
    public function getTableForeignKeys(string $databaseName, string $tableName): array
    {
        $sql = "
            SELECT 
                k.COLUMN_NAME as column_name,
                k.REFERENCED_TABLE_SCHEMA as referenced_database_name,
                k.REFERENCED_TABLE_NAME as referenced_table_name,
                k.REFERENCED_COLUMN_NAME as referenced_column_name
            FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
            WHERE k.TABLE_SCHEMA = :database_name 
            AND k.TABLE_NAME = :table_name
            AND k.REFERENCED_TABLE_NAME IS NOT NULL
            ORDER BY k.ORDINAL_POSITION";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':database_name' => $databaseName,
            ':table_name' => $tableName
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Lists the size of all databases in the MySQL server connection
     *
     * @param bool $ignoreSystemDatabases Whether to ignore system databases (information_schema, mysql, performance_schema, sys)
     * @return Generator<array{database: string, size: float}>
     * @throws Exception
     */
    public function listDatabaseSizes(bool $ignoreSystemDatabases = false): Generator
    {
        try {
            $sql = "SHOW DATABASES";
            $stmt = $this->pdo->query($sql);
            $databases = $stmt->fetchAll(PDO::FETCH_COLUMN);

            if ($ignoreSystemDatabases) {
                $ignoreDatabases = ['information_schema', 'mysql', 'performance_schema', 'sys'];
                $databases = array_filter($databases, function ($database) use ($ignoreDatabases) {
                    return !in_array(strtolower($database), array_map('strtolower', $ignoreDatabases));
                });
            }

            foreach ($databases as $database) {
                $database = strval($database);

                $sizeSql = "SELECT ROUND(SUM(data_length + index_length) / 1024 / 1024, 2) AS size 
                            FROM information_schema.tables 
                            WHERE table_schema = ?";
                $sizeStmt = $this->pdo->prepare($sizeSql);
                $sizeStmt->execute([$database]);
                $size = (float) $sizeStmt->fetchColumn();

                yield [
                    'database' => $database,
                    'size' => $size
                ];
            }
        } catch (PDOException $e) {
            throw new Exception("Failed to list database sizes: " . $e->getMessage());
        }
    }

    /**
     * Creates a table in the target database with the same structure as the source table
     *
     * @param Domain $targetDomain
     * @param string $databaseName
     * @param string $tableName
     * @return void
     * @throws Exception
     */
    public function createTableFromSource(
        Domain $targetDomain,
        string $databaseName,
        string $tableName
    ): void {
        $targetDatabaseExists = Helpers::databaseExists($targetDomain->pdo, $databaseName);
        if (!$targetDatabaseExists) {
            throw new MissingTargetDatabase($databaseName);
        }

        $targetTableExists = Helpers::tableExists($targetDomain->pdo, $databaseName, $tableName);
        if ($targetTableExists) {
            throw new TargetTableAlreadyExists($tableName);
        }

        $createTableStatement = $this->getCreateTableStatement($tableName);

        $fullCreateTableStatement = "USE `{$databaseName}`;\n" . $createTableStatement;

        $targetDomain->pdo->exec($fullCreateTableStatement);
    }

    /**
     * Lists the size of all tables in a given database
     *
     * @param string $databaseName
     * @return Generator<array{table: string, size: float}>
     * @throws Exception
     */
    public function listTableSizes(string $databaseName): Generator
    {
        try {
            $sql = "
                SELECT 
                    table_name AS 'Table', 
                    ROUND(SUM(data_length + index_length), 1) AS 'Size'
                FROM information_schema.tables 
                WHERE table_schema = :database_name
                GROUP BY table_name, (data_length + index_length)
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':database_name' => $databaseName]);
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($results as $result) {
                yield [
                    'table' => $result['Table'],
                    'size' => (float) $result['Size']
                ];
            }
        } catch (PDOException $e) {
            throw new Exception("Failed to list table sizes for database {$databaseName}: " . $e->getMessage());
        } catch (Exception $e) {
            throw new Exception("Error listing table sizes for database {$databaseName}: " . $e->getMessage());
        }
    }

    /**
     * Lists the number of entries (rows) in all tables of a given database
     *
     * @param string $databaseName
     * @return Generator<array{table: string, count: int}>
     * @throws Exception
     */
    public function listTableEntryCounts(string $databaseName): Generator
    {
        try {
            $sql = "
                SELECT 
                    table_name AS 'Table', 
                    table_rows AS 'Count'
                FROM information_schema.tables 
                WHERE table_schema = :database_name
                AND table_type = 'BASE TABLE'
            ";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':database_name' => $databaseName]);
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($results as $result) {
                yield [
                    'table' => $result['Table'],
                    'count' => (int) $result['Count']
                ];
            }
        } catch (PDOException $e) {
            throw new Exception("Failed to list table entry counts for database {$databaseName}: " . $e->getMessage());
        } catch (Exception $e) {
            throw new Exception("Error listing table entry counts for database {$databaseName}: " . $e->getMessage());
        }
    }
}
