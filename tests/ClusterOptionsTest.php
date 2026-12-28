<?php

namespace Tests;

use Core\Manticore\ManticoreConnector;
use Core\Manticore\ManticoreMysqliFetcher;
use PHPUnit\Framework\TestCase;

class ClusterOptionsFetcher extends ManticoreMysqliFetcher
{
    public array $queries = [];
    public array $status = [];

    public function __construct()
    {
    }

    public function query($sql, $logQuery = true, $attempt = 0)
    {
        $this->queries[] = $sql;
        return true;
    }

    public function fetch($query, $log = true)
    {
        return $this->status;
    }

    public function escape_string($value): string
    {
        return str_replace(["\\", "'"], ["\\\\", "\\'"], $value);
    }

    public function getConnectionError(): string
    {
        return '';
    }
}

final class ClusterOptionsTest extends TestCase
{
    public function testCreateAddsEscapedGaleraOptions(): void
    {
        $fetcher = new ClusterOptionsFetcher();
        $connector = $this->connector($fetcher);
        $connector->setClusterOptions("gcache.size=16G;gcache.name=o'hare");

        self::assertTrue($connector->createCluster());
        self::assertSame(["CREATE CLUSTER test_cluster 'gcache.size=16G;gcache.name=o\\'hare' AS options"], $fetcher->queries);
    }

    public function testJoinAddsGaleraOptions(): void
    {
        $fetcher = new ClusterOptionsFetcher();
        $connector = $this->connector($fetcher);
        $connector->setClusterOptions('gcache.size=16G');

        self::assertTrue($connector->joinCluster('worker-0.service'));
        self::assertSame(["JOIN CLUSTER test_cluster at 'worker-0.service:9312' 'gcache.size=16G' AS options"], $fetcher->queries);
    }

    public function testEmptyOptionsRetainExistingQueries(): void
    {
        $fetcher = new ClusterOptionsFetcher();
        $connector = $this->connector($fetcher);

        self::assertTrue($connector->createCluster());
        self::assertTrue($connector->joinCluster('worker-0.service'));
        self::assertSame(['CREATE CLUSTER test_cluster', "JOIN CLUSTER test_cluster at 'worker-0.service:9312'"], $fetcher->queries);
    }

    public function testAlreadyJoinedNodeDoesNotApplyNewOptions(): void
    {
        $fetcher = new ClusterOptionsFetcher();
        $fetcher->status = [['Counter' => 'cluster_name', 'Value' => 'test_cluster']];
        $connector = $this->connector($fetcher);
        $connector->setClusterOptions('gcache.size=16G');

        self::assertTrue($connector->joinCluster('worker-0.service'));
        self::assertSame([], $fetcher->queries);
    }

    private function connector(ClusterOptionsFetcher $fetcher): ManticoreConnector
    {
        $connector = new class(null, null, 'test', -1, false) extends ManticoreConnector {
            public function setFetcher(ManticoreMysqliFetcher $fetcher): void
            {
                $this->fetcher = $fetcher;
            }
        };
        $connector->setFetcher($fetcher);
        return $connector;
    }
}
