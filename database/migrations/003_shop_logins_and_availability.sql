-- 003: shop owner logins, bikes that can be switched on/off, clearer booking steps

CREATE TABLE IF NOT EXISTS shop_users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    username VARCHAR(60) NOT NULL UNIQUE,
    pass_hash VARCHAR(255) NOT NULL,
    role ENUM('owner') NOT NULL DEFAULT 'owner',
    must_change_pw TINYINT(1) NOT NULL DEFAULT 1,
    last_login DATETIME NULL DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX (shop_id),
    FOREIGN KEY (shop_id) REFERENCES shops(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE bikes ADD COLUMN IF NOT EXISTS active TINYINT(1) NOT NULL DEFAULT 1;

ALTER TABLE bookings MODIFY status ENUM('new','confirmed','picked_up','completed','cancelled','refused') NOT NULL DEFAULT 'new';

ALTER TABLE bookings ADD INDEX IF NOT EXISTS bike_dates (bike_id, pickup_date);
