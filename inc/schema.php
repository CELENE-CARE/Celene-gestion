<?php
/* Création des tables (appelée par install.php). Sans effet si elles existent déjà. */
function create_schema(PDO $pdo, string $prefix): void {
  $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
  $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL UNIQUE,
    nom VARCHAR(190) NOT NULL,
    mdp VARCHAR(255) NOT NULL,
    niveau VARCHAR(16) NOT NULL DEFAULT 'view',
    proprietaire TINYINT(1) NOT NULL DEFAULT 0,
    actif TINYINT(1) NOT NULL DEFAULT 1,
    session_gen INT NOT NULL DEFAULT 0,
    cree DATETIME NOT NULL,
    derniere_connexion DATETIME NULL
  ) $o");
  $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}docs (
    path VARCHAR(190) NOT NULL PRIMARY KEY,
    parent VARCHAR(190) NOT NULL,
    data LONGTEXT NOT NULL,
    maj DATETIME NOT NULL,
    par VARCHAR(32) NULL,
    KEY parent_idx (parent)
  ) $o");
  $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}meta (
    k VARCHAR(64) NOT NULL PRIMARY KEY,
    v BIGINT NOT NULL DEFAULT 0
  ) $o");
  $pdo->exec("INSERT IGNORE INTO {$prefix}meta (k, v) VALUES ('rev', 1)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}attempts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(64) NOT NULL,
    ts INT NOT NULL,
    KEY ip_idx (ip, ts)
  ) $o");
  $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}centres (
    id VARCHAR(40) NOT NULL PRIMARY KEY,
    nom VARCHAR(190) NOT NULL,
    ordre INT NOT NULL DEFAULT 0,
    actif TINYINT(1) NOT NULL DEFAULT 1,
    cree DATETIME NOT NULL
  ) $o");
  $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}user_centres (
    user_id INT UNSIGNED NOT NULL,
    centre_id VARCHAR(40) NOT NULL,
    PRIMARY KEY (user_id, centre_id)
  ) $o");
  $pdo->exec("INSERT IGNORE INTO {$prefix}meta (k, v) VALUES ('schema', 0)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}tokens (
    hash CHAR(64) NOT NULL PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    kind VARCHAR(16) NOT NULL,
    expires INT NOT NULL,
    KEY user_idx (user_id)
  ) $o");
  $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}assets (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    nom VARCHAR(255) NOT NULL,
    type VARCHAR(100) NOT NULL,
    taille BIGINT NOT NULL,
    cree DATETIME NOT NULL,
    par VARCHAR(32) NULL
  ) $o");
}
