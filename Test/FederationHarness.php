<?php

use Kanboard\Plugin\LanParty\Schema;

trait FederationHarness
{
    private int $now = 1800000000;
    private array $deliveries = [];

    private function peerDatabase(string $dsn = 'sqlite::memory:'): PDO
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = new PDO($dsn);
        Schema\version_4($db);
        Schema\version_5($db);
        Schema\version_6($db);
        Schema\version_7($db);
        Schema\version_8($db);
        Schema\version_9($db);
        return $db;
    }

    private function deliver(int $index, bool $drop = false): mixed
    {
        $callback = $this->deliveries[$index];
        unset($this->deliveries[$index]);
        return $drop ? null : $callback();
    }
}
