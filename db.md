# Money Tracker — Database Setup & Schema

Database setup and schema reference for **Money Tracker** (MariaDB / MySQL, `utf8mb4`).

## 1. Setup SQL

Run as a privileged MariaDB/MySQL user (replace `'your_secure_password'` to match `$pass` in `db.php`):

```sql
-- =====================================================================
-- Money Tracker — full database setup (MariaDB / MySQL)
-- =====================================================================

CREATE DATABASE IF NOT EXISTS budget_tracker
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

-- '127.0.0.1' / '%' covers TCP connections from db.php ($host = '127.0.0.1');
-- 'localhost' covers local UNIX socket connections.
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
    budget_month VARCHAR(7) NOT NULL,            -- YYYY-MM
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
    original_category_id INT NULL DEFAULT NULL,  -- category entered before moving to Miscellaneous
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

-- Starting balance, deposits and withdrawals entered manually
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
```

## 2. How Budget Actions Affect the Database

- **Save Budget (`set_budget`)**: Upserts `monthly_budgets` for `(user_id, budget_month)`, replaces all rows in `budget_allocations` for that `budget_id` (putting any unallocated remainder under `Savings`), and calls `rebalance_month()` so expenses match the new envelopes.
- **Copy Budget (`copy_specific_budget`)**: Copies `monthly_budgets.total_amount` and `budget_allocations` from a previous month into the target month, then runs `rebalance_month()`.
- **Reset Month's Budget (`reset_budget`)**: Deletes the `monthly_budgets` row for `(user_id, budget_month)`. Because `budget_allocations.budget_id` uses `ON DELETE CASCADE`, all category allocations for that month are removed automatically. `rebalance_month()` then moves any expenses logged that month into `Miscellaneous` while saving their original category in `expenses.original_category_id` so they automatically restore if a new budget is set later.

## 3. Connection & Service Notes

- `db.php` connects via TCP to `127.0.0.1` (`$host = '127.0.0.1'`, `$db = 'budget_tracker'`, charset `utf8mb4`).
- `index.php` automatically runs `CREATE TABLE IF NOT EXISTS` for `income`, `notifications`, and `savings_transactions`, adds `expenses.original_category_id` if missing, and ensures `Savings` and `Miscellaneous` exist in `categories`.
- Ensure MariaDB is running (`sudo systemctl status mariadb`). On WSL where `systemd-tmpfiles-setup.service` is masked, `/etc/systemd/system/mariadb.service.d/runtime-dir.conf` (`RuntimeDirectory=mysqld`) ensures `/run/mysqld` is created before `mariadbd` starts.

```

## 2. How Budget Actions Affect the Database

- **Save Budget (`set_budget`)**: Upserts `monthly_budgets` for `(user_id, budget_month)`, replaces all rows in `budget_allocations` for that `budget_id` (putting any unallocated remainder under `Savings`), and calls `rebalance_month()` so expenses match the new envelopes.
- **Copy Budget (`copy_specific_budget`)**: Copies `monthly_budgets.total_amount` and `budget_allocations` from a previous month into the target month, then runs `rebalance_month()`.
- **Reset Month's Budget (`reset_budget`)**: Deletes the `monthly_budgets` row for `(user_id, budget_month)`. Because `budget_allocations.budget_id` uses `ON DELETE CASCADE`, all category allocations for that month are removed automatically. `rebalance_month()` then moves any expenses logged that month into `Miscellaneous` while saving their original category in `expenses.original_category_id` so they automatically restore if a new budget is set later.

## 3. Connection & Service Notes

- `db.php` connects via TCP to `127.0.0.1` (`$host = '127.0.0.1'`, `$db = 'budget_tracker'`, charset `utf8mb4`).
- `index.php` automatically runs `CREATE TABLE IF NOT EXISTS` for `income`, `notifications`, and `savings_transactions`, adds `expenses.original_category_id` if missing, and ensures `Savings` and `Miscellaneous` exist in `categories`.
- Ensure MariaDB is running (`sudo systemctl status mariadb`). On WSL where `systemd-tmpfiles-setup.service` is masked, `/etc/systemd/system/mariadb.service.d/runtime-dir.conf` (`RuntimeDirectory=mysqld`) ensures `/run/mysqld` is created before `mariadbd` starts.