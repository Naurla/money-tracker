-- =====================================================================
-- Budget Tracker — full database setup (MariaDB on Kali / MySQL)
-- Run as root:   sudo mariadb < setup.sql
-- =====================================================================

CREATE DATABASE IF NOT EXISTS budget_tracker;

-- '%' covers connections from other machines (e.g. your host PC);
-- 'localhost' covers PHP running inside the same VM.
CREATE USER IF NOT EXISTS 'expense_user'@'%'         IDENTIFIED BY 'your_secure_password';
CREATE USER IF NOT EXISTS 'expense_user'@'localhost' IDENTIFIED BY 'your_secure_password';
GRANT ALL PRIVILEGES ON budget_tracker.* TO 'expense_user'@'%';
GRANT ALL PRIVILEGES ON budget_tracker.* TO 'expense_user'@'localhost';
FLUSH PRIVILEGES;

USE budget_tracker;

CREATE TABLE IF NOT EXISTS categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS monthly_budgets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    budget_month VARCHAR(7) NOT NULL,
    total_amount DECIMAL(10,2) NOT NULL,
    UNIQUE KEY unique_user_month (user_id, budget_month)
);

CREATE TABLE IF NOT EXISTS budget_allocations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    budget_id INT NOT NULL,
    category_id INT NOT NULL,
    percentage DECIMAL(5,2) NOT NULL,
    allocated_amount DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (budget_id) REFERENCES monthly_budgets(id) ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS expenses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    category_id INT NOT NULL,
    original_category_id INT NULL DEFAULT NULL,   -- category it was entered under before moving to Miscellaneous
    expense_date DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS income (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    income_date DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    notif_key VARCHAR(100) NOT NULL,
    budget_month VARCHAR(7) NULL,
    type ENUM('status','event') NOT NULL DEFAULT 'event',
    level VARCHAR(10) NOT NULL,
    title VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_user_key (user_id, notif_key)
);

-- Starting balance, deposits and withdrawals you enter yourself
CREATE TABLE IF NOT EXISTS savings_transactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    type ENUM('deposit','withdrawal') NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    note VARCHAR(255) NOT NULL DEFAULT '',
    txn_date DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

INSERT IGNORE INTO categories (name) VALUES
('Housing & Rent'),
('Food & Groceries'),
('Transportation'),
('Utilities & Bills'),
('Entertainment'),
('Health & Fitness'),
('Miscellaneous'),
('Savings');