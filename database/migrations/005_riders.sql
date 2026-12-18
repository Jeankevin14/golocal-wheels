-- 005: riders = people who book. Everyone starts as not verified; the team checks the driving licence
-- (by call or WhatsApp) and marks the rider verified with their licence number. Not verified riders can still book.

CREATE TABLE IF NOT EXISTS riders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    phone VARCHAR(10) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL,
    status ENUM('unverified','verified') NOT NULL DEFAULT 'unverified',
    licence_no VARCHAR(20) NOT NULL DEFAULT '',
    verified_at DATETIME NULL DEFAULT NULL,
    verified_by INT NULL DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE bookings ADD COLUMN IF NOT EXISTS rider_id INT NULL DEFAULT NULL;

ALTER TABLE bookings ADD INDEX IF NOT EXISTS rider_id (rider_id);

INSERT IGNORE INTO riders (phone, name, created_at)
    SELECT RIGHT(customer_phone, 10), MAX(customer_name), MIN(created_at) FROM bookings
    WHERE LENGTH(customer_phone) >= 10 GROUP BY RIGHT(customer_phone, 10);

UPDATE bookings b JOIN riders r ON r.phone = RIGHT(b.customer_phone, 10) SET b.rider_id = r.id WHERE b.rider_id IS NULL;
