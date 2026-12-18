-- 006: online checks through Cashfree Secure ID (switched off until the keys are in app/.env).
-- Riders can be verified by licence number + date of birth, or by sharing their licence from DigiLocker.
-- Bike number plates can be checked (owner, insurance, blacklist / stolen status).

ALTER TABLE riders ADD COLUMN IF NOT EXISTS dob DATE NULL DEFAULT NULL;

ALTER TABLE riders ADD COLUMN IF NOT EXISTS verify_method ENUM('manual','licence','digilocker') NULL DEFAULT NULL;

ALTER TABLE riders ADD COLUMN IF NOT EXISTS dl_name VARCHAR(100) NOT NULL DEFAULT '';

ALTER TABLE riders ADD COLUMN IF NOT EXISTS dl_expiry VARCHAR(20) NOT NULL DEFAULT '';

ALTER TABLE riders ADD COLUMN IF NOT EXISTS dg_ref VARCHAR(50) NOT NULL DEFAULT '';

UPDATE riders SET verify_method='manual' WHERE status='verified' AND verify_method IS NULL;

CREATE TABLE IF NOT EXISTS bike_papers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    bike_id INT NOT NULL,
    reg_no VARCHAR(15) NOT NULL UNIQUE,
    result ENUM('not_checked','ok','problem','not_found') NOT NULL DEFAULT 'not_checked',
    owner VARCHAR(100) NOT NULL DEFAULT '',
    model VARCHAR(120) NOT NULL DEFAULT '',
    rc_status VARCHAR(30) NOT NULL DEFAULT '',
    insurance_upto VARCHAR(20) NOT NULL DEFAULT '',
    blacklist VARCHAR(255) NOT NULL DEFAULT '',
    checked_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX (bike_id),
    FOREIGN KEY (bike_id) REFERENCES bikes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS verify_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('licence','digilocker','rc') NOT NULL,
    ref VARCHAR(50) NOT NULL,
    target_id INT NOT NULL,
    result VARCHAR(30) NOT NULL DEFAULT '',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX (kind, target_id), INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
