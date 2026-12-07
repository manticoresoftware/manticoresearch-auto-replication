<?php

namespace Core\Manticore;

use Core\K8s\Resources;
use Core\Logger\Logger;

class ManticoreJson
{
    protected $conf = [];
    private string $path;
    protected string $clusterName;
    private int $binaryPort;

    public function __construct($clusterName, $binaryPort = 9312)
    {
        $this->clusterName = $clusterName;
        $this->binaryPort = $binaryPort;

        if (defined('DEV')) {
            $this->conf = [

                "clusters" => [
                    "m_cluster" => [
                        "nodes" => "192.168.0.1:".$this->binaryPort.",92.168.0.1:".$this->binaryPort,
                        "options" => "",
                        "indexes" => ["pq", "tests"],
                    ],
                ],

                "indexes" => [
                    "pq" => [
                        "type" => "percolate",
                        "path" => "pq",
                    ],
                    "tests" => [
                        "type" => "rt",
                        "path" => "tests",
                    ],

                ],
            ];
            $this->path = '/tmp/manticore.json';
        } else {
            $this->path = '/var/lib/manticore/manticore.json';
            $this->conf = $this->readConf();
        }
    }


    public function hasCluster(): bool
    {
        return isset($this->conf['clusters'][$this->clusterName]);
    }

    public function getClusterNodes()
    {
        if (!isset($this->conf['clusters'][$this->clusterName]['nodes'])) {
            return [];
        }
        $nodes = $this->conf['clusters'][$this->clusterName]['nodes'];
        if (is_array($nodes)) {
            return $nodes;
        }
        if (trim($nodes) === '') {
            return [];
        }

        return explode(',', $nodes);
    }

    public function updateNodesList(array $nodesList): void
    {
        Logger::info("Update nodes list");
        Logger::debug("Update nodes list ".json_encode($nodesList));
        if ($nodesList !== []) {
            $newNodes = implode(',', $nodesList);

            if (!isset($this->conf['clusters'][$this->clusterName]['nodes'])
                || $newNodes !== $this->conf['clusters'][$this->clusterName]['nodes']
            ) {
                $this->conf['clusters'][$this->clusterName]['nodes'] = $newNodes;
                $this->saveConf();
            }
        }
    }

    public function filterClusterNodesByAvailability($port, $shortClusterName, $attempts): void
    {
        $nodes = $this->getClusterNodes();
        if ($nodes === []) {
            return;
        }

        Logger::info("Filter cluster nodes by availability");
        Logger::debug("Stored cluster nodes ".json_encode($nodes));

        $this->replaceNodesList($this->findAvailableNodes($nodes, $port, $shortClusterName, $attempts));
    }

    /** Probe candidate host:port entries without changing the saved configuration. */
    public function findAvailableNodes(array $nodes, $port, $shortClusterName, $attempts): array
    {
        $availableNodes = [];
        foreach ($nodes as $node) {
            $node = trim($node);
            if ($node === '') {
                continue;
            }

            $hostname = $this->extractHostFromNode($node);
            try {
                $connection = $this->getManticoreConnection($hostname, $port, $shortClusterName, $attempts);
                if (!$connection->checkClusterName()) {
                    Logger::warning("Cluster name mismatch at $hostname");
                    continue;
                }
                $availableNodes[] = $node;
            } catch (\RuntimeException $exception) {
                Logger::error("Node at $hostname no more available\n".$exception->getMessage());
            }
        }

        return $availableNodes;
    }

    public function getConf()
    {
        return $this->conf;
    }

    public function startManticore()
    {
        exec('supervisorctl start searchd');
    }

    public function stopManticore()
    {
        exec('supervisorctl stop searchd');
    }

    public function checkNodesAvailability(Resources $resources, $port, $shortClusterName, $attempts): void
    {
        $nodes = $resources->getPodsFullHostnames();
        $availableNodes = [];

        $skipSelf = true;
        if (count($nodes) > 1) {
            $skipSelf = false;
        }
        foreach ($nodes as $hostname) {
            // Skip current node

            if (!$skipSelf && strpos($hostname, gethostname()) === 0) {
                $availableNodes[] = $hostname.':'.$this->binaryPort;
                continue;
            }


            try {
                $connection = $this->getManticoreConnection($hostname, $port, $shortClusterName, $attempts);
                if (!$connection->checkClusterName()) {
                    Logger::warning("Cluster name mismatch at $hostname");
                    continue;
                }
                $availableNodes[] = $hostname.':'.$this->binaryPort;
            } catch (\RuntimeException $exception) {
                Logger::error("Node at $hostname no more available\n".$exception->getMessage());
            }
        }

        $this->updateNodesList($availableNodes);
    }

    public function isAllNodesNonPrimary(Resources $resources, $qlPort): bool
    {
        $nodes = $resources->getPodsIp();

        $nonPrimaryNodesCount = 0;
        foreach ($nodes as $hostname => $ip) {
            if ($hostname === gethostname()) {
                continue;
            }

            try {
                $connection =$this->getManticoreConnection($ip, $qlPort, $this->clusterName, 60);
                if (!$connection->isClusterPrimary()) {
                    $nonPrimaryNodesCount++;
                }
            } catch (\RuntimeException $exception) {
                Logger::error("Node at $ip no more available\n".$exception->getMessage());
            }
        }

        return (count($nodes) === $nonPrimaryNodesCount);
    }

    protected function getManticoreConnection($hostname, $port, $shortClusterName, $attempts): ManticoreConnector
    {
        return new ManticoreConnector($hostname, $port, $shortClusterName, $attempts);
    }

    protected function extractHostFromNode(string $node): string
    {
        $parts = explode(':', $node);
        return $parts[0];
    }

    /** Replace the saved peers, including explicitly clearing the list. */
    public function setClusterNodes(array $nodesList): void
    {
        $this->replaceNodesList($nodesList);
    }

    protected function replaceNodesList(array $nodesList): void
    {
        $newNodes = implode(',', $nodesList);

        if (!isset($this->conf['clusters'][$this->clusterName]['nodes'])
            || $newNodes !== $this->conf['clusters'][$this->clusterName]['nodes']
        ) {
            $this->conf['clusters'][$this->clusterName]['nodes'] = $newNodes;
            $this->saveConf();
        }
    }

    protected function readConf(): array
    {
        if (file_exists($this->path)) {
            try {
                $manticoreJson = file_get_contents($this->path);
                Logger::debug("Manticore json content: ".$manticoreJson);
                return json_decode($manticoreJson, true);
            } catch (\Exception $exception) {
                return [];
            }
        } else {
            return [];
        }
    }

    /**
     * @throws \JsonException
     */
    protected function saveConf(): void
    {
        Logger::info("Save manticore.json");
        Logger::debug("Save manticore.json ".json_encode($this->conf));
        file_put_contents($this->path, json_encode($this->conf, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }
}
