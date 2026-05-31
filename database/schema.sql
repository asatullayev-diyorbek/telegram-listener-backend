CREATE TABLE IF NOT EXISTS messages (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_slug       VARCHAR(50)  NOT NULL DEFAULT 'default',
    message_id         INT          NOT NULL,
    chat_id            BIGINT       NOT NULL,
    chat_type          VARCHAR(20)  NOT NULL DEFAULT '',
    sender_id          BIGINT       NULL,
    sender_name        VARCHAR(255) NOT NULL DEFAULT '',
    username           VARCHAR(100) NULL,
    `date`             DATETIME     NOT NULL,
    `out`              TINYINT(1)   NOT NULL DEFAULT 0,
    `text`             TEXT         NOT NULL,
    media_exists       TINYINT(1)   NOT NULL DEFAULT 0,
    media_type         VARCHAR(20)  NULL,
    media_path         VARCHAR(500) NULL,
    media_size         INT UNSIGNED NULL,
    media_skipped      TINYINT(1)   NOT NULL DEFAULT 0,
    media_skip_reason  VARCHAR(50)  NULL,
    media_downloadable TINYINT(1)   NOT NULL DEFAULT 0,
    created_at         TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_account_chat_msg (account_slug, chat_id, message_id),
    INDEX      idx_account_slug    (account_slug),
    INDEX      idx_date            (`date`),
    INDEX      idx_chat_date       (chat_id, `date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dialogs (
    account_slug VARCHAR(50)   NOT NULL DEFAULT 'default',
    chat_id      VARCHAR(30)   NOT NULL,
    type         VARCHAR(20)   NOT NULL DEFAULT '',
    name         VARCHAR(255)  NOT NULL DEFAULT '',
    username     VARCHAR(100)  NULL,
    updated_at   TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (account_slug, chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS whitelist (
    account_slug VARCHAR(50)  NOT NULL DEFAULT 'default',
    chat_id      VARCHAR(30)  NOT NULL,
    enabled      TINYINT(1)   NOT NULL DEFAULT 0,
    created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (account_slug, chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS download_queue (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_slug VARCHAR(50)  NOT NULL DEFAULT 'default',
    log_date     DATE         NOT NULL,
    chat_id      BIGINT       NOT NULL,
    message_id   INT          NOT NULL,
    created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_account_chat_msg (account_slug, chat_id, message_id),
    INDEX      idx_dq_account      (account_slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS accounts (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug       VARCHAR(50)   NOT NULL UNIQUE,
    phone      VARCHAR(30)   NOT NULL,
    name       VARCHAR(255)  NOT NULL DEFAULT '',
    status     VARCHAR(20)   NOT NULL DEFAULT 'pending_code',
    error_msg  TEXT          NULL,
    created_at TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
