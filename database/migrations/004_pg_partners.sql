-- 004: PG owners (paying guest) as possible partners. Admin only: never shown on the website.

CREATE TABLE IF NOT EXISTS pgs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    city VARCHAR(20) NOT NULL,
    name VARCHAR(120) NOT NULL,
    area VARCHAR(120) NOT NULL DEFAULT '',
    phone VARCHAR(20) NOT NULL DEFAULT '',
    whatsapp VARCHAR(20) NOT NULL DEFAULT '',
    owner_name VARCHAR(80) NOT NULL DEFAULT '',
    status ENUM('to_contact','interested','partner','not_interested') NOT NULL DEFAULT 'to_contact',
    notes TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pg_comments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    pg_id INT NOT NULL,
    note TEXT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX (pg_id),
    FOREIGN KEY (pg_id) REFERENCES pgs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
