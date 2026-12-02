<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// The VM's security policy (e.g. SELinux) blocks PCRE's JIT compiler; turn it off to avoid warnings.
ini_set('pcre.jit', '0');

// Use Philippine time for "today" — the VirtualBox server clock is often on UTC,
// which would make the "no future expenses" rule cut off at 8 AM local time.
date_default_timezone_set('Asia/Manila');

require_once 'db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$user_id    = 1;
$today      = date('Y-m-d');
$this_month = date('Y-m');

$active_month = $_GET['month'] ?? $this_month;
if (!valid_month($active_month) || $active_month > $this_month) {
    $active_month = $this_month; // only the current month and past months can be viewed
}

// Dates you can pick: inside the month being viewed, and never after today.
$date_min = $active_month . '-01';
$date_max = min($today, date('Y-m-t', strtotime($date_min)));
$category_filter = (isset($_GET['category_filter']) && ctype_digit((string)$_GET['category_filter']))
    ? (int)$_GET['category_filter'] : '';

/* =====================================================================
   HELPERS
   ===================================================================== */

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function js($v) { return json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); }
function peso($n) { return '₱' . number_format((float)$n, 2); }
function month_label($m) { return date('F Y', strtotime($m . '-01')); }
function valid_month($m) {
    if (!is_string($m) || strlen($m) !== 7) return false;
    $dt = DateTime::createFromFormat('!Y-m', $m);
    return $dt && $dt->format('Y-m') === $m;
}

function flash($type, $msg) { $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg]; }

function redirect_to($month) {
    header('Location: index.php?month=' . urlencode($month));
    exit();
}

/** Returns an error message, or null if the date is real, not in the future, and inside the month being viewed. */
function entry_date_error($d, $what = 'Expenses') {
    global $today, $active_month;
    $dt = DateTime::createFromFormat('!Y-m-d', (string)$d);
    if (!$dt || $dt->format('Y-m-d') !== $d) {
        return 'Please enter a valid date.';
    }
    if ($d > $today) {
        return "$what cannot be dated in the future (" . date('M j, Y', strtotime($d)) . ').';
    }
    if (substr($d, 0, 7) !== $active_month) {
        return 'Please pick a date within ' . month_label($active_month) . ', or switch to that month first.';
    }
    return null;
}

/** Finds the first category whose name matches one of $names, or creates $names[0]. */
function find_or_create_category(array $names) {
    global $conn;
    $stmt = $conn->prepare("SELECT id FROM categories WHERE name = ? LIMIT 1");
    foreach ($names as $name) {
        $stmt->bind_param("s", $name);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if ($row) return (int)$row['id'];
    }
    $ins = $conn->prepare("INSERT INTO categories (name) VALUES (?)");
    $ins->bind_param("s", $names[0]);
    $ins->execute();
    return (int)$conn->insert_id;
}

/** Budgeted amount for one category in one month (0 if no budget / no allocation). */
function category_allocation($month, $cat_id) {
    global $conn, $user_id;
    $q = $conn->prepare("SELECT COALESCE(SUM(ba.allocated_amount), 0) AS amt
                         FROM budget_allocations ba
                         JOIN monthly_budgets mb ON mb.id = ba.budget_id
                         WHERE mb.user_id = ? AND mb.budget_month = ? AND ba.category_id = ?");
    $q->bind_param("isi", $user_id, $month, $cat_id);
    $q->execute();
    return (float)$q->get_result()->fetch_assoc()['amt'];
}

function category_spent($month, $cat_id) {
    global $conn, $user_id;
    $q = $conn->prepare("SELECT COALESCE(SUM(amount), 0) AS amt FROM expenses
                         WHERE user_id = ? AND category_id = ? AND DATE_FORMAT(expense_date, '%Y-%m') = ?");
    $q->bind_param("iis", $user_id, $cat_id, $month);
    $q->execute();
    return (float)$q->get_result()->fetch_assoc()['amt'];
}

/** How much a budgeted category is over its budget in a month (0 if not over). */
function category_overflow($month, $cat_id) {
    return max(0, category_spent($month, $cat_id) - category_allocation($month, $cat_id));
}

/**
 * Decides where an expense really goes.
 * A category with no budget that month (or Savings / Miscellaneous itself) is
 * re-filed under Miscellaneous and paid out of Savings.
 * Returns [final_category_id, original_category_id|null, paid_from_savings].
 */
function resolve_expense_category($cat_id, $expense_date) {
    global $savings_cat_id, $misc_cat_id;
    if ($cat_id === $misc_cat_id || $cat_id === $savings_cat_id) {
        return [$misc_cat_id, null, true];
    }
    if (category_allocation(substr($expense_date, 0, 7), $cat_id) > 0) {
        return [$cat_id, null, false];
    }
    return [$misc_cat_id, $cat_id, true];
}

/**
 * Savings across ALL months (or one month if $month is given).
 *  added = leftover "Savings" allocations of each month's budget (up to this month)
 *  used  = expenses paid from savings: anything in Savings/Miscellaneous, or in a
 *          category that had no budget in the month it was spent,
 *          PLUS whatever a budgeted category spent above its budget (the overflow).
 */
function savings_summary($month = null) {
    global $conn, $user_id, $savings_cat_id, $misc_cat_id, $today, $this_month;

    $sql = "SELECT COALESCE(SUM(ba.allocated_amount), 0) AS amt
            FROM budget_allocations ba
            JOIN monthly_budgets mb ON mb.id = ba.budget_id
            WHERE mb.user_id = ? AND ba.category_id = ? AND " . ($month ? "mb.budget_month = ?" : "mb.budget_month <= ?");
    $m = $month ?? $this_month;
    $q = $conn->prepare($sql);
    $q->bind_param("iis", $user_id, $savings_cat_id, $m);
    $q->execute();
    $added = (float)$q->get_result()->fetch_assoc()['amt'];

    $sql = "SELECT COALESCE(SUM(e.amount), 0) AS amt
            FROM expenses e
            WHERE e.user_id = ? AND e.expense_date <= ?
              AND (e.category_id IN (?, ?) OR NOT EXISTS (
                    SELECT 1 FROM budget_allocations ba
                    JOIN monthly_budgets mb ON mb.id = ba.budget_id
                    WHERE mb.user_id = e.user_id
                      AND mb.budget_month = DATE_FORMAT(e.expense_date, '%Y-%m')
                      AND ba.category_id = e.category_id
                      AND ba.allocated_amount > 0))";
    if ($month) {
        $sql .= " AND DATE_FORMAT(e.expense_date, '%Y-%m') = ?";
        $q = $conn->prepare($sql);
        $q->bind_param("isiis", $user_id, $today, $savings_cat_id, $misc_cat_id, $month);
    } else {
        $q = $conn->prepare($sql);
        $q->bind_param("isii", $user_id, $today, $savings_cat_id, $misc_cat_id);
    }
    $q->execute();
    $unbudgeted = (float)$q->get_result()->fetch_assoc()['amt'];

    // Over-budget amounts: whatever a budgeted category spent above its budget, per month, is covered by Savings.
    $sql = "SELECT COALESCE(SUM(GREATEST(s.spent - a.alloc, 0)), 0) AS amt
            FROM (SELECT DATE_FORMAT(expense_date, '%Y-%m') AS m, category_id, SUM(amount) AS spent
                  FROM expenses WHERE user_id = ? AND expense_date <= ?
                  GROUP BY DATE_FORMAT(expense_date, '%Y-%m'), category_id) s
            JOIN (SELECT mb.budget_month AS m, ba.category_id, SUM(ba.allocated_amount) AS alloc
                  FROM budget_allocations ba JOIN monthly_budgets mb ON mb.id = ba.budget_id
                  WHERE mb.user_id = ? AND ba.allocated_amount > 0 AND ba.category_id NOT IN (?, ?)
                  GROUP BY mb.budget_month, ba.category_id) a
              ON a.m = s.m AND a.category_id = s.category_id";
    if ($month) {
        $sql .= " WHERE s.m = ?";
        $q = $conn->prepare($sql);
        $q->bind_param("isiiis", $user_id, $today, $user_id, $savings_cat_id, $misc_cat_id, $month);
    } else {
        $q = $conn->prepare($sql);
        $q->bind_param("isiii", $user_id, $today, $user_id, $savings_cat_id, $misc_cat_id);
    }
    $q->execute();
    $overspent = (float)$q->get_result()->fetch_assoc()['amt'];

    $used = $unbudgeted + $overspent;
    return ['added' => $added, 'unbudgeted' => $unbudgeted, 'overspent' => $overspent, 'used' => $used, 'balance' => $added - $used];
}

/** Saves a one-off event (e.g. "paid from Savings") to the notification bell. */
function add_event_notification($level, $title, $message, $month, $expense_id = null) {
    global $conn, $user_id;
    // Keys for expense-related notices start with "event:exp<ID>:" so they can be removed with the expense.
    $key  = 'event:' . ($expense_id ? "exp{$expense_id}:" : '') . bin2hex(random_bytes(8));
    $stmt = $conn->prepare("INSERT INTO notifications (user_id, notif_key, budget_month, type, level, title, message) VALUES (?, ?, ?, 'event', ?, ?, ?)");
    $stmt->bind_param("isssss", $user_id, $key, $month, $level, $title, $message);
    $stmt->execute();
}

/**
 * Keeps the bell in step with the budget: each current problem is saved once (by key),
 * updated when its numbers change (and shown as unread again if the headline changed),
 * and removed once it no longer applies. $month = null is for account-wide notices.
 */
function sync_notifications($month, array $alerts) {
    global $conn, $user_id;
    $up = $conn->prepare("INSERT INTO notifications (user_id, notif_key, budget_month, type, level, title, message)
                          VALUES (?, ?, ?, 'status', ?, ?, ?)
                          ON DUPLICATE KEY UPDATE
                              is_read = IF(title <> VALUES(title), 0, is_read),
                              level   = VALUES(level),
                              title   = VALUES(title),
                              message = VALUES(message)");
    $keys = [];
    foreach ($alerts as [$level, $title, $msg, $key]) {
        $keys[] = $key;
        $up->bind_param("isssss", $user_id, $key, $month, $level, $title, $msg);
        $up->execute();
    }

    $sql    = "DELETE FROM notifications WHERE user_id = ? AND type = 'status' AND " . ($month === null ? "budget_month IS NULL" : "budget_month = ?");
    $types  = "i";
    $params = [$user_id];
    if ($month !== null) { $types .= "s"; $params[] = $month; }
    if ($keys) {
        $sql   .= " AND notif_key NOT IN (" . implode(',', array_fill(0, count($keys), '?')) . ")";
        $types .= str_repeat("s", count($keys));
        $params = array_merge($params, $keys);
    }
    $del = $conn->prepare($sql);
    $del->bind_param($types, ...$params);
    $del->execute();
}

function time_ago($ts) {
    $diff = time() - strtotime($ts);
    if ($diff < 60)     return 'just now';
    if ($diff < 3600)   return floor($diff / 60) . 'm ago';
    if ($diff < 86400)  return floor($diff / 3600) . 'h ago';
    if ($diff < 604800) return floor($diff / 86400) . 'd ago';
    return date('M j', strtotime($ts));
}

/** Removes the "taken from Savings" notices that belong to one expense. */
function delete_expense_notifications($expense_id) {
    global $conn, $user_id;
    $like = 'event:exp' . (int)$expense_id . ':%';
    $d = $conn->prepare("DELETE FROM notifications WHERE user_id = ? AND notif_key LIKE ?");
    $d->bind_param("is", $user_id, $like);
    $d->execute();
}

/**
 * Keeps a month's expenses consistent with its budget after the budget changes:
 *  - expenses parked in Miscellaneous whose original category now HAS a budget move back into it;
 *  - expenses in a category that no longer has a budget move to Miscellaneous (paid from Savings).
 */
function rebalance_month($month) {
    global $conn, $user_id, $savings_cat_id, $misc_cat_id, $cat_names;

    $q = $conn->prepare("SELECT DISTINCT ba.category_id FROM budget_allocations ba
                         JOIN monthly_budgets mb ON mb.id = ba.budget_id
                         WHERE mb.user_id = ? AND mb.budget_month = ? AND ba.allocated_amount > 0");
    $q->bind_param("is", $user_id, $month);
    $q->execute();
    $budgeted = [];
    foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $cid = (int)$r['category_id'];
        if ($cid !== $savings_cat_id && $cid !== $misc_cat_id) $budgeted[$cid] = true;
    }

    $q = $conn->prepare("SELECT id, category_id, original_category_id FROM expenses WHERE user_id = ? AND DATE_FORMAT(expense_date, '%Y-%m') = ?");
    $q->bind_param("is", $user_id, $month);
    $q->execute();
    $rows = $q->get_result()->fetch_all(MYSQLI_ASSOC);

    $up = $conn->prepare("UPDATE expenses SET category_id = ?, original_category_id = ? WHERE id = ? AND user_id = ?");
    $moved_in = []; $moved_out = [];
    foreach ($rows as $r) {
        $id   = (int)$r['id'];
        $cid  = (int)$r['category_id'];
        $orig = $r['original_category_id'] !== null ? (int)$r['original_category_id'] : null;
        if ($cid === $misc_cat_id && $orig !== null && isset($budgeted[$orig])) {
            $new_cat = $orig; $new_orig = null;
            $moved_in[$cat_names[$orig] ?? 'a category'] = true;
            delete_expense_notifications($id);
        } elseif ($cid !== $misc_cat_id && $cid !== $savings_cat_id && !isset($budgeted[$cid])) {
            $new_cat = $misc_cat_id; $new_orig = $cid;
            $moved_out[$cat_names[$cid] ?? 'a category'] = true;
        } else {
            continue;
        }
        $up->bind_param("iiii", $new_cat, $new_orig, $id, $user_id);
        $up->execute();
    }
    if ($moved_in) {
        flash('success', 'Expenses for ' . implode(', ', array_keys($moved_in)) . ' were moved out of ' . $cat_names[$misc_cat_id] . ' into their new budget and refunded to Savings.');
    }
    if ($moved_out) {
        flash('warning', implode(', ', array_keys($moved_out)) . ' no longer has a budget, so its expenses this month were moved to ' . $cat_names[$misc_cat_id] . ' and are paid from Savings.');
    }
}

/** Pop-up (and bell) notification after an expense is added or edited. */
function expense_feedback($expense_id, $title, $amount, $final_cat, $orig_cat, $from_savings, $month, $verb, $over_before = 0) {
    global $cat_names, $misc_cat_id;

    if ($from_savings) {
        $sav = savings_summary();
        $why = $orig_cat
            ? '"' . ($cat_names[$orig_cat] ?? 'That category') . '" has no budget for ' . month_label($month)
            : 'Miscellaneous spending is not budgeted';
        flash('warning', "$why, so \"$title\" was $verb under {$cat_names[$misc_cat_id]} and deducted from your Savings. Overall savings left: " . peso($sav['balance']) . '.');
        add_event_notification('warning', peso($amount) . " taken from Savings for \"$title\"",
            "$why, so it was filed under {$cat_names[$misc_cat_id]}. Overall savings left: " . peso($sav['balance']) . '.', $month, $expense_id);
        if ($sav['balance'] < 0) {
            flash('error', 'Your overall savings are now negative (' . peso($sav['balance']) . '). Reduce unbudgeted spending or give this category its own budget.');
        }
        return;
    }

    $name  = $cat_names[$final_cat] ?? 'This category';
    $alloc = category_allocation($month, $final_cat);
    $spent = category_spent($month, $final_cat);
    $pct   = $alloc > 0 ? round($spent / $alloc * 100) : 0;

    if ($spent > $alloc) {
        $over  = $spent - $alloc;
        $extra = max(0, $over - $over_before);   // the part THIS expense pushed over
        $sav   = savings_summary();
        flash('error', "Over budget: $name is now " . peso($over) . " over its " . peso($alloc) . " budget"
            . ($extra > 0 ? ', so ' . peso($extra) . ' was taken from your Savings' : '') . '. Overall savings left: ' . peso($sav['balance']) . '.');
        if ($extra > 0) {
            add_event_notification('danger', peso($extra) . " taken from Savings to cover $name",
                "\"$title\" pushed $name over its " . peso($alloc) . ' budget, so the extra came out of Savings. Overall savings left: ' . peso($sav['balance']) . '.',
                $month, $expense_id);
        }
        if ($sav['balance'] < 0) {
            flash('error', 'Your overall savings are now negative (' . peso($sav['balance']) . '). Cut back on spending or raise this budget.');
        }
    } elseif ($pct >= 80) {
        flash('warning', "Heads up: $name has used $pct% of its budget. Only " . peso($alloc - $spent) . " left for " . month_label($month) . '.');
    } else {
        flash('success', "Expense $verb. $name has " . peso($alloc - $spent) . " left.");
    }
}

/* =====================================================================
   SETUP (tables, special categories)
   ===================================================================== */

$conn->query("CREATE TABLE IF NOT EXISTS income (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    income_date DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

// Notification bell
$conn->query("CREATE TABLE IF NOT EXISTS notifications (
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
)");

// Show MySQL timestamps in Philippine time too (matches PHP's timezone above).
$conn->query("SET time_zone = '+08:00'");

// Remember which category an expense was originally entered under before it was moved to Miscellaneous.
$col_check = $conn->query("SHOW COLUMNS FROM expenses LIKE 'original_category_id'");
if ($col_check && $col_check->num_rows === 0) {
    $conn->query("ALTER TABLE expenses ADD COLUMN original_category_id INT NULL DEFAULT NULL");
}

$savings_cat_id = find_or_create_category(['Savings']);
$misc_cat_id    = find_or_create_category(['Miscellaneous', 'Other Expenses']);

$all_categories = $conn->query("SELECT * FROM categories ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$cat_names = [];
foreach ($all_categories as $c) { $cat_names[(int)$c['id']] = $c['name']; }

/* =====================================================================
   FORM ACTIONS
   ===================================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'open_notification') {
        $nid = (int)($_POST['notification_id'] ?? 0);
        $q = $conn->prepare("SELECT budget_month FROM notifications WHERE id = ? AND user_id = ?");
        $q->bind_param("ii", $nid, $user_id);
        $q->execute();
        $row = $q->get_result()->fetch_assoc();
        $u = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
        $u->bind_param("ii", $nid, $user_id);
        $u->execute();
        redirect_to(($row && valid_month($row['budget_month'])) ? $row['budget_month'] : $active_month);
    }
    elseif ($action === 'mark_all_read') {
        $u = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0");
        $u->bind_param("i", $user_id);
        $u->execute();
        redirect_to($active_month);
    }
    elseif ($action === 'clear_read') {
        // Budget warnings stay while the problem still exists; read one-off events are removed.
        $d = $conn->prepare("DELETE FROM notifications WHERE user_id = ? AND is_read = 1 AND type = 'event'");
        $d->bind_param("i", $user_id);
        $d->execute();
        redirect_to($active_month);
    }

    if ($action === 'set_budget') {
        $month = $_POST['budget_month'] ?? '';
        if (!valid_month($month)) { flash('error', 'Invalid budget month.'); redirect_to($active_month); }

        $total_budget = abs((float)($_POST['total_budget'] ?? 0));
        $allocations  = [];
        foreach (($_POST['allocations'] ?? []) as $cid => $amt) {
            $cid = (int)$cid;
            if ($cid === $savings_cat_id || $cid === $misc_cat_id) continue; // never budgeted directly
            $allocations[$cid] = max(0, (float)$amt);
        }
        $total_allocated = array_sum($allocations);

        if ($total_budget > 0 && $total_allocated <= $total_budget) {
            $stmt = $conn->prepare("INSERT INTO monthly_budgets (user_id, budget_month, total_amount) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE total_amount = ?");
            $stmt->bind_param("isdd", $user_id, $month, $total_budget, $total_budget);
            $stmt->execute();

            $b_query = $conn->prepare("SELECT id FROM monthly_budgets WHERE user_id = ? AND budget_month = ?");
            $b_query->bind_param("is", $user_id, $month);
            $b_query->execute();
            $budget_id = (int)$b_query->get_result()->fetch_assoc()['id'];

            $del = $conn->prepare("DELETE FROM budget_allocations WHERE budget_id = ?");
            $del->bind_param("i", $budget_id);
            $del->execute();

            $stmt_alloc = $conn->prepare("INSERT INTO budget_allocations (budget_id, category_id, percentage, allocated_amount) VALUES (?, ?, ?, ?)");
            foreach ($allocations as $cat_id => $amount) {
                if ($amount > 0) {
                    $percent = ($amount / $total_budget) * 100;
                    $stmt_alloc->bind_param("iidd", $budget_id, $cat_id, $percent, $amount);
                    $stmt_alloc->execute();
                }
            }

            $leftover_savings = $total_budget - $total_allocated;
            if ($leftover_savings > 0) {
                $savings_percent = ($leftover_savings / $total_budget) * 100;
                $stmt_alloc->bind_param("iidd", $budget_id, $savings_cat_id, $savings_percent, $leftover_savings);
                $stmt_alloc->execute();
            }
            flash('success', 'Budget saved for ' . month_label($month) . '. ' . peso($leftover_savings) . ' goes to Savings.');
            rebalance_month($month);
        } else {
            flash('error', 'Budget not saved: allocations (' . peso($total_allocated) . ') are more than the total budget (' . peso($total_budget) . ').');
        }
        redirect_to($month);
    }
    elseif ($action === 'copy_specific_budget') {
        $target_month = $_POST['target_month'] ?? '';
        $source_month = $_POST['source_month'] ?? '';
        if (!valid_month($target_month) || !valid_month($source_month)) { flash('error', 'Invalid month selected.'); redirect_to($active_month); }

        $p_query = $conn->prepare("SELECT id, total_amount FROM monthly_budgets WHERE user_id = ? AND budget_month = ?");
        $p_query->bind_param("is", $user_id, $source_month);
        $p_query->execute();
        $p_res = $p_query->get_result();

        if ($p_res->num_rows > 0) {
            $source_budget    = $p_res->fetch_assoc();
            $source_budget_id = (int)$source_budget['id'];
            $total_budget     = (float)$source_budget['total_amount'];

            $stmt = $conn->prepare("INSERT INTO monthly_budgets (user_id, budget_month, total_amount) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE total_amount = ?");
            $stmt->bind_param("isdd", $user_id, $target_month, $total_budget, $total_budget);
            $stmt->execute();

            $t_query = $conn->prepare("SELECT id FROM monthly_budgets WHERE user_id = ? AND budget_month = ?");
            $t_query->bind_param("is", $user_id, $target_month);
            $t_query->execute();
            $target_budget_id = (int)$t_query->get_result()->fetch_assoc()['id'];

            $conn->query("DELETE FROM budget_allocations WHERE budget_id = $target_budget_id");
            $copy_alloc = $conn->query("SELECT category_id, percentage, allocated_amount FROM budget_allocations WHERE budget_id = $source_budget_id");
            $stmt_copy  = $conn->prepare("INSERT INTO budget_allocations (budget_id, category_id, percentage, allocated_amount) VALUES (?, ?, ?, ?)");
            while ($al = $copy_alloc->fetch_assoc()) {
                $stmt_copy->bind_param("iidd", $target_budget_id, $al['category_id'], $al['percentage'], $al['allocated_amount']);
                $stmt_copy->execute();
            }
            flash('success', 'Copied the ' . month_label($source_month) . ' budget into ' . month_label($target_month) . '.');
            rebalance_month($target_month);
        }
        redirect_to($target_month);
    }
    elseif ($action === 'add_income') {
        $title       = trim($_POST['title'] ?? '');
        $amount      = abs((float)($_POST['amount'] ?? 0));
        $income_date = $_POST['income_date'] ?? '';
        if ($err = entry_date_error($income_date, 'Income')) { flash('error', $err); redirect_to($active_month); }

        if ($amount > 0 && $title !== '') {
            $stmt = $conn->prepare("INSERT INTO income (user_id, title, amount, income_date) VALUES (?, ?, ?, ?)");
            $stmt->bind_param("isds", $user_id, $title, $amount, $income_date);
            $stmt->execute();
            flash('success', 'Income of ' . peso($amount) . ' logged.');
        }
        redirect_to(substr($income_date, 0, 7));
    }
    elseif ($action === 'add_expense' || $action === 'edit_expense') {
        $is_edit      = $action === 'edit_expense';
        $id           = (int)($_POST['expense_id'] ?? 0);
        $title        = trim($_POST['title'] ?? '');
        $amount       = abs((float)($_POST['amount'] ?? 0));
        $category_id  = (int)($_POST['category_id'] ?? 0);
        $expense_date = $_POST['expense_date'] ?? '';

        if ($err = entry_date_error($expense_date)) { flash('error', $err); redirect_to($active_month); }
        if ($title === '' || $amount <= 0 || !isset($cat_names[$category_id])) {
            flash('error', 'Please fill in a title, an amount above zero, and a category.');
            redirect_to($active_month);
        }

        [$final_cat, $orig_cat, $from_savings] = resolve_expense_category($category_id, $expense_date);
        $over_before = $from_savings ? 0 : category_overflow(substr($expense_date, 0, 7), $final_cat);

        if ($is_edit) {
            delete_expense_notifications($id); // old "taken from Savings" notice no longer applies
            $stmt = $conn->prepare("UPDATE expenses SET title = ?, amount = ?, category_id = ?, original_category_id = ?, expense_date = ? WHERE id = ? AND user_id = ?");
            $stmt->bind_param("sdiisii", $title, $amount, $final_cat, $orig_cat, $expense_date, $id, $user_id);
        } else {
            $stmt = $conn->prepare("INSERT INTO expenses (user_id, title, amount, category_id, original_category_id, expense_date) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("isdiis", $user_id, $title, $amount, $final_cat, $orig_cat, $expense_date);
        }
        $stmt->execute();
        $expense_id = $is_edit ? $id : (int)$conn->insert_id;

        expense_feedback($expense_id, $title, $amount, $final_cat, $orig_cat, $from_savings, substr($expense_date, 0, 7), $is_edit ? 'updated' : 'recorded', $over_before);
        redirect_to(substr($expense_date, 0, 7));
    }
    elseif ($action === 'delete_expense') {
        $id  = (int)($_POST['expense_id'] ?? 0);
        $del = $conn->prepare("DELETE FROM expenses WHERE id = ? AND user_id = ?");
        $del->bind_param("ii", $id, $user_id);
        $del->execute();
        delete_expense_notifications($id);
        flash('success', 'Expense deleted.');
        redirect_to($active_month);
    }
    elseif ($action === 'delete_income') {
        $id  = (int)($_POST['income_id'] ?? 0);
        $del = $conn->prepare("DELETE FROM income WHERE id = ? AND user_id = ?");
        $del->bind_param("ii", $id, $user_id);
        $del->execute();
        flash('success', 'Income entry deleted.');
        redirect_to($active_month);
    }
}

/* =====================================================================
   PAGE DATA
   ===================================================================== */

$flashes = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);

// Categories you can put money into in the budget form (Savings & Misc are automatic).
$budget_categories = array_values(array_filter($all_categories, fn($c) => !in_array((int)$c['id'], [$savings_cat_id, $misc_cat_id], true)));
// Categories you can pick when recording an expense (Savings is never picked directly).
$expense_categories = array_values(array_filter($all_categories, fn($c) => (int)$c['id'] !== $savings_cat_id));

$available_budgets = $conn->query("SELECT DISTINCT budget_month FROM monthly_budgets WHERE user_id = $user_id ORDER BY budget_month DESC")->fetch_all(MYSQLI_ASSOC);

// Fixed colour per category (follows the category, not its rank). Savings is always green.
$palette        = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#6a4ce2', '#ec4647'];
$savings_color  = '#008a17';
$other_color    = '#9c9c9c';
$cat_colors     = [$savings_cat_id => $savings_color, $misc_cat_id => $other_color];
$i = 0;
foreach ($budget_categories as $c) { $cat_colors[(int)$c['id']] = $palette[$i++] ?? $other_color; }

/** Everything needed to show one month: budget, envelopes, spending, savings, pacing. */
function month_report($month) {
    global $conn, $user_id, $budget_categories, $cat_names, $cat_colors, $this_month;

    $q = $conn->prepare("SELECT SUM(amount) AS total_income FROM income WHERE user_id = ? AND DATE_FORMAT(income_date, '%Y-%m') = ?");
    $q->bind_param("is", $user_id, $month);
    $q->execute();
    $total_income = (float)($q->get_result()->fetch_assoc()['total_income'] ?? 0);

    $q = $conn->prepare("SELECT * FROM monthly_budgets WHERE user_id = ? AND budget_month = ?");
    $q->bind_param("is", $user_id, $month);
    $q->execute();
    $budget_data = $q->get_result()->fetch_assoc();
    $has_budget  = (bool)$budget_data;
    $total_budget_limit = $has_budget ? (float)$budget_data['total_amount'] : 0;

    $allocations = [];
    if ($has_budget) {
        $bid = (int)$budget_data['id'];
        $q = $conn->prepare("SELECT category_id, SUM(allocated_amount) AS amt FROM budget_allocations WHERE budget_id = ? GROUP BY category_id");
        $q->bind_param("i", $bid);
        $q->execute();
        $res = $q->get_result();
        while ($r = $res->fetch_assoc()) { $allocations[(int)$r['category_id']] = (float)$r['amt']; }
    }

    // Spending this month, grouped by (category, original category).
    $q = $conn->prepare("SELECT category_id, original_category_id, SUM(amount) AS amt FROM expenses
                         WHERE user_id = ? AND DATE_FORMAT(expense_date, '%Y-%m') = ?
                         GROUP BY category_id, original_category_id");
    $q->bind_param("is", $user_id, $month);
    $q->execute();
    $spend_rows = $q->get_result()->fetch_all(MYSQLI_ASSOC);

    $spent_by_cat = [];
    foreach ($spend_rows as $r) {
        $cid = (int)$r['category_id'];
        $spent_by_cat[$cid] = ($spent_by_cat[$cid] ?? 0) + (float)$r['amt'];
    }

    // Envelopes = categories with money budgeted this month.
    $envelopes = [];
    foreach ($budget_categories as $c) {
        $cid   = (int)$c['id'];
        $alloc = $allocations[$cid] ?? 0;
        if ($alloc <= 0) continue;
        $spent = $spent_by_cat[$cid] ?? 0;
        $pct   = $spent / $alloc * 100;
        $envelopes[$cid] = [
            'id'        => $cid,
            'name'      => $c['name'],
            'allocated' => $alloc,
            'spent'     => $spent,
            'remaining' => $alloc - $spent,
            'pct'       => $pct,
            // "full" = spent exactly the budget (e.g. rent paid in full) — not a warning.
            'status'    => abs($spent - $alloc) < 0.005 ? 'full' : ($pct > 100 ? 'over' : ($pct >= 80 ? 'near' : 'ok')),
            'color'     => $cat_colors[$cid],
        ];
    }

    // Everything not inside an envelope this month was paid from Savings.
    $unbudgeted_spent     = 0;
    $unbudgeted_breakdown = []; // original category name => amount
    foreach ($spend_rows as $r) {
        $cid = (int)$r['category_id'];
        if (isset($envelopes[$cid])) continue;
        $amt  = (float)$r['amt'];
        $src  = $r['original_category_id'] !== null ? (int)$r['original_category_id'] : $cid;
        $name = $cat_names[$src] ?? 'Unknown';
        $unbudgeted_spent += $amt;
        $unbudgeted_breakdown[$name] = ($unbudgeted_breakdown[$name] ?? 0) + $amt;
    }
    arsort($unbudgeted_breakdown);

    // What was spent per category, counting Misc expenses under the category they were entered as.
    $spent_by_origin = [];
    foreach ($spend_rows as $r) {
        $src = $r['original_category_id'] !== null ? (int)$r['original_category_id'] : (int)$r['category_id'];
        $spent_by_origin[$src] = ($spent_by_origin[$src] ?? 0) + (float)$r['amt'];
    }

    $envelope_allocated       = array_sum(array_column($envelopes, 'allocated'));
    $envelope_spent           = array_sum(array_column($envelopes, 'spent'));
    $total_spent              = $envelope_spent + $unbudgeted_spent;
    $overspent_total          = array_sum(array_map(fn($e) => max(0, -$e['remaining']), $envelopes)); // covered by Savings
    $remaining_category_funds = array_sum(array_map(fn($e) => max(0, $e['remaining']), $envelopes));  // unused money in envelopes
    $sav_month                = savings_summary($month);

    // Pacing
    $days_in_month  = (int)date('t', strtotime($month . '-01'));
    $is_current     = $month === $this_month;
    $is_past        = $month < $this_month;
    $current_day    = $is_current ? (int)date('j') : ($is_past ? $days_in_month : 0);
    $days_remaining = $is_current ? ($days_in_month - $current_day + 1) : 0;
    $expected_ratio = $current_day / $days_in_month;

    return compact('total_income', 'has_budget', 'total_budget_limit', 'allocations', 'envelopes',
        'unbudgeted_spent', 'unbudgeted_breakdown', 'spent_by_origin', 'overspent_total', 'envelope_allocated', 'envelope_spent', 'total_spent',
        'remaining_category_funds', 'sav_month', 'days_in_month', 'is_current', 'is_past',
        'current_day', 'days_remaining', 'expected_ratio');
}

/** Budget warnings for one month: [level, title, message, unique key]. */
function build_alerts($month, array $r) {
    extract($r);
    $alerts = [];
    if (!$has_budget) return $alerts;
    $label = month_label($month);

    foreach ($envelopes as $env) {
        $name = $env['name'];
        $cid  = $env['id'];
        $pct  = round($env['pct']);
        if ($env['status'] === 'over') {
            $over  = $env['spent'] - $env['allocated'];
            $donor = null;
            foreach ($envelopes as $o) {
                if ($o['id'] !== $cid && $o['remaining'] > 0 && (!$donor || $o['remaining'] > $donor['remaining'])) $donor = $o;
            }
            $msg = peso($over) . " was taken from Savings to cover it. ";
            $msg .= $is_past
                ? "You spent $pct% of the budget in $label. Raise $name's budget next month or plan to spend less on it."
                : "Pause $name spending for the rest of the month, or raise its budget by " . peso($over) . " in Edit Budget.";
            if ($donor && !$is_past) $msg .= " {$donor['name']} still has " . peso($donor['remaining']) . " unused that you could move.";
            $alerts[] = ['danger', "$name is over budget by " . peso($over), $msg, "over:$month:$cid"];
        } elseif ($env['status'] === 'near') {
            $msg = 'Only ' . peso($env['remaining']) . ' left';
            $msg .= $is_current ? " for the next $days_remaining day(s) — about " . peso($env['remaining'] / max(1, $days_remaining)) . ' per day.' : " in $label.";
            $alerts[] = ['warning', "$name is at $pct% of its budget", $msg, "near:$month:$cid"];
        } elseif ($env['status'] === 'full') {
            // Spent exactly the budget (e.g. rent paid in full) — nothing to warn about.
        } elseif ($is_current && ($env['spent'] / $env['allocated']) > $expected_ratio + 0.15) {
            $alerts[] = ['info', "$name is spending ahead of pace",
                "$pct% used but only " . round($expected_ratio * 100) . "% of the month has passed. Keep it under " . peso($env['remaining'] / max(1, $days_remaining)) . " per day to stay within budget.",
                "pace:$month:$cid"];
        } elseif ($is_past && $pct < 50) {
            $msg = $env['spent'] > 0
                ? "Only $pct% of " . peso($env['allocated']) . " was used in $label."
                : "Nothing was spent from its " . peso($env['allocated']) . " budget in $label.";
            $alerts[] = ['info', "$name budget was mostly unused",
                $msg . " You can lower this category's budget next month and let the difference go to Savings.", "unused:$month:$cid"];
        }
    }

    if ($total_income > 0 && $total_budget_limit > $total_income) {
        $alerts[] = ['warning', "Budget is higher than income ($label)",
            'The budget is ' . peso($total_budget_limit) . ' but only ' . peso($total_income) . " income is logged. Reduce the budget by " . peso($total_budget_limit - $total_income) . ' or log any missing income.',
            "over_income:$month"];
    }
    if ($sav_month['used'] > 0 && $sav_month['used'] > $sav_month['added']) {
        $parts = [];
        if ($sav_month['unbudgeted'] > 0) $parts[] = peso($sav_month['unbudgeted']) . ' for categories without a budget';
        if ($sav_month['overspent'] > 0)  $parts[] = peso($sav_month['overspent']) . ' to cover over-budget categories';
        $alerts[] = ['warning', "More came out of Savings than went in ($label)",
            peso($sav_month['used']) . ' was taken from Savings (' . implode(' and ', $parts) . '), but only ' . peso($sav_month['added']) . ' was added. Older savings are being used up — consider raising the budgets that keep going over.',
            "unbudgeted:$month"];
    }
    return $alerts;
}

$sav_overall = savings_summary();
$report      = month_report($active_month);
extract($report);

// Bring the notification bell up to date (the viewed month, this month, and account-wide notices).
$alerts = build_alerts($active_month, $report);
sync_notifications($active_month, $alerts);
if ($active_month !== $this_month) {
    sync_notifications($this_month, build_alerts($this_month, month_report($this_month)));
}
$global_alerts = [];
if ($sav_overall['balance'] < 0) {
    $global_alerts[] = ['danger', 'Overall savings are negative',
        'You have spent ' . peso(abs($sav_overall['balance'])) . ' more from Savings than you have saved. Cut unbudgeted spending or budget for those categories.',
        'savings_negative'];
}
sync_notifications(null, $global_alerts);

$alerts   = array_merge($global_alerts, $alerts); // used by the printed report
$severity = ['danger' => 0, 'warning' => 1, 'info' => 2];
usort($alerts, fn($a, $b) => $severity[$a[0]] <=> $severity[$b[0]]);

$iq = $conn->prepare("SELECT * FROM income WHERE user_id = ? AND DATE_FORMAT(income_date, '%Y-%m') = ? ORDER BY income_date DESC, id DESC");
$iq->bind_param("is", $user_id, $active_month);
$iq->execute();
$income_rows = $iq->get_result()->fetch_all(MYSQLI_ASSOC);

$nq = $conn->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY updated_at DESC, id DESC LIMIT 30");
$nq->bind_param("i", $user_id);
$nq->execute();
$notifications = $nq->get_result()->fetch_all(MYSQLI_ASSOC);

$nq = $conn->prepare("SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0");
$nq->bind_param("i", $user_id);
$nq->execute();
$unread_count = (int)$nq->get_result()->fetch_assoc()['c'];

/* ---------- Expense log ---------- */
$expense_sql = "SELECT e.*, c.name AS category_name, oc.name AS original_category_name
                FROM expenses e
                JOIN categories c ON e.category_id = c.id
                LEFT JOIN categories oc ON e.original_category_id = oc.id
                WHERE e.user_id = ? AND DATE_FORMAT(e.expense_date, '%Y-%m') = ?";
if ($category_filter !== '') {
    $expense_sql .= " AND (e.category_id = ? OR e.original_category_id = ?)";
}
$expense_sql .= " ORDER BY e.expense_date DESC, e.id DESC";
$exp_query = $conn->prepare($expense_sql);
if ($category_filter !== '') {
    $exp_query->bind_param("isii", $user_id, $active_month, $category_filter, $category_filter);
} else {
    $exp_query->bind_param("is", $user_id, $active_month);
}
$exp_query->execute();
$expenses = $exp_query->get_result()->fetch_all(MYSQLI_ASSOC);

/* ---------- Chart data ---------- */
$pie_labels = []; $pie_values = []; $pie_colors = [];
foreach ($envelopes as $env) { $pie_labels[] = $env['name']; $pie_values[] = $env['allocated']; $pie_colors[] = $env['color']; }
if (($allocations[$savings_cat_id] ?? 0) > 0) {
    $pie_labels[] = 'Savings'; $pie_values[] = $allocations[$savings_cat_id]; $pie_colors[] = $savings_color;
}

$status_meta = [
    'ok'   => ['label' => 'On track',    'icon' => '✓', 'color' => '#0aac23', 'bg' => '#e8f5e9', 'text' => '#006c10'],
    'full' => ['label' => 'Fully used',  'icon' => '✓', 'color' => '#0aac23', 'bg' => '#e8f5e9', 'text' => '#006c10'],
    'near' => ['label' => 'Near limit',  'icon' => '!', 'color' => '#fbb315', 'bg' => '#fff6e0', 'text' => '#8a5a00'],
    'over' => ['label' => 'Over budget', 'icon' => '✕', 'color' => '#dc3c3d', 'bg' => '#fdecec', 'text' => '#b3261e'],
];
$alert_meta = [
    'danger'  => ['icon' => '✕', 'border' => '#dc3c3d', 'bg' => '#fdecec', 'text' => '#b3261e'],
    'warning' => ['icon' => '!', 'border' => '#fbb315', 'bg' => '#fff6e0', 'text' => '#8a5a00'],
    'info'    => ['icon' => 'i', 'border' => '#257de0', 'bg' => '#e8f1fd', 'text' => '#1757ac'],
];
$toast_meta = [
    'success' => ['icon' => '✓', 'border' => '#0aac23', 'bg' => '#e8f5e9', 'text' => '#006c10'],
    'warning' => $alert_meta['warning'],
    'error'   => $alert_meta['danger'],
];

/** Meter: fill up to the budget, striped red for anything over, tick mark at the budget line. */
function meter_html($allocated, $spent, $status_color) {
    $scale    = max($allocated, $spent, 0.01);
    $in       = min($spent, $allocated) / $scale * 100;
    $over     = max(0, $spent - $allocated) / $scale * 100;
    $marker   = $allocated / $scale * 100;
    $html  = '<div class="meter relative h-3 w-full rounded-full bg-[#eef1ec] overflow-hidden">';
    $html .= '<div class="absolute inset-y-0 left-0 rounded-l-full" style="width:' . $in . '%;background:' . $status_color . '"></div>';
    if ($over > 0) {
        $html .= '<div class="absolute inset-y-0 rounded-r-full meter-over" style="left:calc(' . $in . '% + 2px);width:calc(' . $over . '% - 2px)"></div>';
        $html .= '<div class="absolute inset-y-0 w-0.5 bg-[#191919]" style="left:' . $marker . '%" title="Budget limit"></div>';
    }
    $html .= '</div>';
    return $html;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Budget & Expense Tracker</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2.2.0"></script>
    <style>
        .savings-stripe { background: repeating-linear-gradient(45deg, #008a17 0 4px, #8fd19b 4px 7px); }
        .meter-over { background: repeating-linear-gradient(45deg, #dc3c3d 0 6px, #f08b8c 6px 10px); }
        .toast { animation: toastIn .25s ease-out; }
        @keyframes toastIn { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: none; } }
        @media print {
            body { background: white !important; color: black !important; padding: 0 !important; font-size: 12px; }
            header, .no-print, .filter-bar, .pacing-banner, #toastStack { display: none !important; }
            .print-report-container { display: block !important; width: 100% !important; margin: 0 !important; padding: 0 !important; box-shadow: none !important; border: none !important; }
            table { width: 100% !important; border-collapse: collapse !important; margin-bottom: 20px !important; font-size: 11px; }
            th, td { border: 1px solid #ccc !important; padding: 6px 8px !important; text-align: left; }
            th { background-color: #f2f2f2 !important; color: black !important; }
        }
        .print-report-container { display: none; }
    </style>
</head>
<body class="bg-[#f4f7f4] text-[#333333] font-sans p-6 md:p-10">

    <!-- Pop-up notifications (after saving) -->
    <div id="toastStack" class="fixed top-4 right-4 z-[60] flex flex-col gap-3 w-[min(420px,calc(100vw-2rem))]">
        <?php foreach ($flashes as $f): $m = $toast_meta[$f['type']] ?? $toast_meta['success']; ?>
            <div class="toast flex items-start gap-3 p-4 rounded-xl shadow-lg border-l-8" role="alert" data-sticky="<?= $f['type'] === 'error' ? '1' : '0' ?>"
                 style="background:<?= $m['bg'] ?>;border-color:<?= $m['border'] ?>;color:<?= $m['text'] ?>">
                <span class="shrink-0 w-6 h-6 rounded-full flex items-center justify-center text-white text-xs font-bold" style="background:<?= $m['border'] ?>"><?= $m['icon'] ?></span>
                <p class="text-sm font-semibold flex-1"><?= h($f['msg']) ?></p>
                <button onclick="this.parentElement.remove()" class="text-lg leading-none opacity-60 hover:opacity-100" aria-label="Dismiss">&times;</button>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- Header Navigation -->
    <header class="no-print bg-[#2c4219] text-white p-6 rounded-xl shadow-lg mb-8 flex flex-col md:flex-row justify-between items-center gap-4">
        <div class="font-bold text-2xl tracking-wide">Monthly Budget & Expense Tracker</div>

        <form class="flex items-center gap-3 bg-[#385522] px-4 py-2 rounded-lg" method="GET">
            <label class="text-sm font-semibold">Month:</label>
            <input type="month" name="month" value="<?= h($active_month) ?>" max="<?= $this_month ?>" onchange="this.form.submit()" class="bg-white text-[#2c4219] px-3 py-1.5 rounded-md font-bold focus:outline-none">
        </form>

        <div class="flex flex-wrap gap-3">
            <button onclick="openModal('modalIncome')" class="bg-white text-[#2c4219] hover:bg-[#f0f0f0] font-bold px-4 py-2.5 rounded-lg text-sm transition shadow">+ Log Income</button>
            <?php if ($has_budget): ?>
                <button onclick="openModal('modalExpense')" class="bg-white text-[#2c4219] hover:bg-[#f0f0f0] font-bold px-4 py-2.5 rounded-lg text-sm transition shadow">+ Record Expense</button>
                <button onclick="openModal('modalBudget')" class="bg-white text-[#2c4219] hover:bg-[#f0f0f0] font-bold px-4 py-2.5 rounded-lg text-sm transition shadow">⚙️ Edit Budget</button>
                <button onclick="window.print()" class="bg-white text-[#2c4219] hover:bg-[#f0f0f0] font-bold px-4 py-2.5 rounded-lg text-sm transition shadow">Print Report</button>
            <?php else: ?>
                <button onclick="openModal('modalBudget')" class="bg-white text-[#2c4219] hover:bg-[#f0f0f0] font-bold px-4 py-2.5 rounded-lg text-sm transition shadow">Setup Budget</button>
                <button onclick="openModal('modalCopyBudget')" class="bg-white text-[#2c4219] hover:bg-[#f0f0f0] font-bold px-4 py-2.5 rounded-lg text-sm transition shadow">📋 Copy Specific Budget</button>
            <?php endif; ?>
        </div>
        <!-- Notification bell -->
        <div class="relative" id="notifWrap">
            <button type="button" onclick="toggleNotifications(event)" aria-label="Notifications" aria-haspopup="true" aria-expanded="false" id="notifBtn"
                    class="relative bg-white text-[#2c4219] hover:bg-[#f0f0f0] w-11 h-11 rounded-lg flex items-center justify-center shadow transition">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-6 h-6">
                    <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>
                </svg>
                <?php if ($unread_count): ?>
                    <span class="absolute -top-1.5 -right-1.5 bg-[#dc3c3d] text-white text-[11px] font-bold rounded-full min-w-[20px] h-5 px-1 flex items-center justify-center ring-2 ring-[#2c4219]"><?= $unread_count > 9 ? '9+' : $unread_count ?></span>
                <?php endif; ?>
            </button>

            <div id="notifPanel" class="hidden absolute right-0 mt-2 w-[400px] max-w-[calc(100vw-2rem)] bg-white text-[#333] rounded-xl shadow-2xl border border-gray-200 z-50 overflow-hidden">
                <div class="flex items-center justify-between px-4 py-3 border-b border-gray-100">
                    <div>
                        <div class="font-bold text-[#2c4219]">Notifications</div>
                        <div class="text-xs text-gray-500"><?= $unread_count ? $unread_count . ' unread' : 'All caught up' ?></div>
                    </div>
                    <?php if ($unread_count): ?>
                        <form method="POST">
                            <input type="hidden" name="action" value="mark_all_read">
                            <button type="submit" class="text-xs font-semibold text-[#1757ac] hover:underline">Mark all as read</button>
                        </form>
                    <?php endif; ?>
                </div>

                <div class="max-h-[440px] overflow-y-auto divide-y divide-gray-100">
                    <?php foreach ($notifications as $n): $m = $alert_meta[$n['level']] ?? $alert_meta['info']; $unread = !(int)$n['is_read']; ?>
                        <form method="POST">
                            <input type="hidden" name="action" value="open_notification">
                            <input type="hidden" name="notification_id" value="<?= (int)$n['id'] ?>">
                            <button type="submit" class="w-full text-left flex gap-3 px-4 py-3 transition hover:bg-gray-50 <?= $unread ? 'bg-[#f4f8f0]' : '' ?>">
                                <span class="shrink-0 mt-0.5 w-7 h-7 rounded-full flex items-center justify-center text-white text-xs font-bold" style="background:<?= $m['border'] ?>"><?= $m['icon'] ?></span>
                                <span class="flex-1 min-w-0">
                                    <span class="block text-sm <?= $unread ? 'font-bold text-[#191919]' : 'font-medium text-gray-600' ?>"><?= h($n['title']) ?></span>
                                    <span class="block text-xs text-gray-600 mt-0.5 line-clamp-2"><?= h($n['message']) ?></span>
                                    <span class="block text-[11px] text-gray-400 mt-1">
                                        <?= $n['budget_month'] ? h(month_label($n['budget_month'])) . ' · ' : '' ?><?= time_ago($n['updated_at']) ?>
                                    </span>
                                </span>
                                <?php if ($unread): ?><span class="shrink-0 mt-2 w-2.5 h-2.5 rounded-full bg-[#257de0]" aria-label="Unread"></span><?php endif; ?>
                            </button>
                        </form>
                    <?php endforeach; ?>
                    <?php if (!$notifications): ?>
                        <div class="px-4 py-10 text-center text-sm text-gray-500">🎉 No notifications — your budget looks healthy.</div>
                    <?php endif; ?>
                </div>

                <?php if ($notifications): ?>
                    <form method="POST" class="border-t border-gray-100 px-4 py-2.5 text-center bg-gray-50">
                        <input type="hidden" name="action" value="clear_read">
                        <button type="submit" class="text-xs font-semibold text-gray-500 hover:text-gray-700">Clear read notifications</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <?php if ($has_budget && $envelope_allocated > 0 && $current_day > 0):
        $pace_ok = ($envelope_spent / $envelope_allocated) <= $expected_ratio;
        $pace_text = $pace_ok
            ? ($is_current
                ? "💡 Pacing Insight: You're pacing nicely! You have " . peso($remaining_category_funds) . " left across envelopes with $days_remaining day(s) remaining in the month."
                : "💡 Month summary: You finished with " . peso($remaining_category_funds) . " left across envelopes.")
            : ($is_current
                ? "⚠️ Pacing Warning: Envelope spending is " . round($envelope_spent / $envelope_allocated * 100) . "% used on day $current_day of $days_in_month. Check the 🔔 notifications for the categories to slow down on."
                : "⚠️ Month summary: Envelope spending went over the planned amount.");
    ?>
        <div class="pacing-banner <?= $pace_ok ? 'bg-[#e8f5e9] border-[#2e7d32] text-[#2e7d32]' : 'bg-[#fff6e0] border-[#fbb315] text-[#8a5a00]' ?> border-l-8 p-4 rounded-xl mb-8 font-semibold shadow-sm">
            <?= h($pace_text) ?>
        </div>
    <?php endif; ?>


    <?php if (!$has_budget): ?>
        <div class="no-print bg-white rounded-2xl shadow-md p-12 text-center border border-[#cbd5c1] max-w-2xl mx-auto my-12">
            <h2 class="text-2xl font-bold text-[#2c4219] mb-3">No Budget Set for <?= month_label($active_month) ?></h2>
            <p class="text-gray-600 mb-2">Define your total monthly budget from scratch or copy an existing budget setup from any previous month to begin tracking envelopes.</p>
            <p class="text-sm text-[#2e7d32] font-semibold mb-6">Overall savings: <?= peso($sav_overall['balance']) ?></p>
            <div class="flex flex-wrap gap-4 justify-center">
                <button onclick="openModal('modalBudget')" class="bg-[#2c4219] hover:bg-[#485c35] text-white font-bold px-6 py-3 rounded-xl transition shadow">Create Budget Now</button>
                <button onclick="openModal('modalCopyBudget')" class="bg-white border border-[#cbd5c1] text-[#2c4219] hover:bg-gray-50 font-bold px-6 py-3 rounded-xl transition shadow">Copy Specific Month's Budget</button>
            </div>
        </div>
    <?php else: ?>

        <!-- Summary Cards Grid -->
        <div class="no-print grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-5 mb-8">
            <div class="bg-white rounded-2xl p-6 border-t-8 border-[#0288d1] shadow-md">
                <h3 class="text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Total Inflow / Income</h3>
                <div class="text-2xl font-bold text-[#0288d1]"><?= peso($total_income) ?></div>
            </div>
            <div class="bg-white rounded-2xl p-6 border-t-8 border-[#485c35] shadow-md">
                <h3 class="text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Total Budget Limit</h3>
                <div class="text-2xl font-bold text-[#2c4219]"><?= peso($total_budget_limit) ?></div>
            </div>
            <div class="bg-white rounded-2xl p-6 border-t-8 border-[#2e7d32] shadow-md">
                <h3 class="text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Overall Savings</h3>
                <div class="text-2xl font-bold <?= $sav_overall['balance'] < 0 ? 'text-[#c62828]' : 'text-[#2e7d32]' ?>"><?= peso($sav_overall['balance']) ?></div>
                <div class="text-xs text-gray-500 mt-2 leading-relaxed">
                    This month: <span class="text-[#006c10] font-semibold">+<?= peso($sav_month['added']) ?></span>
                    <?php if ($sav_month['unbudgeted'] > 0): ?><br><span class="text-[#c62828] font-semibold">−<?= peso($sav_month['unbudgeted']) ?></span> no-budget spending<?php endif; ?>
                    <?php if ($sav_month['overspent'] > 0): ?><br><span class="text-[#c62828] font-semibold">−<?= peso($sav_month['overspent']) ?></span> to cover over-budget<?php endif; ?>
                </div>
            </div>
            <div class="bg-white rounded-2xl p-6 border-t-8 border-[#c62828] shadow-md">
                <h3 class="text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Total Spent</h3>
                <div class="text-2xl font-bold text-[#c62828]"><?= peso($total_spent) ?></div>
                <?php if ($unbudgeted_spent + $overspent_total > 0): ?>
                    <div class="text-xs text-gray-500 mt-2"><?= peso($unbudgeted_spent + $overspent_total) ?> of it from Savings</div>
                <?php endif; ?>
            </div>
            <div class="bg-white rounded-2xl p-6 border-t-8 border-[#485c35] shadow-md">
                <h3 class="text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Category Envelopes Left</h3>
                <div class="text-2xl font-bold <?= $remaining_category_funds < 0 ? 'text-[#c62828]' : 'text-[#485c35]' ?>"><?= peso($remaining_category_funds) ?></div>
                <div class="text-xs text-gray-500 mt-2">of <?= peso($envelope_allocated) ?> budgeted</div>
            </div>
        </div>

        <!-- Category envelope meters -->
        <section class="no-print bg-white p-6 rounded-2xl shadow-md border border-[#cbd5c1] mb-8">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
                <h3 class="font-bold text-lg text-[#2c4219]">Category Envelopes</h3>
                <div class="flex flex-wrap gap-4 text-xs text-gray-600">
                    <?php foreach (array_diff_key($status_meta, ['full' => 1]) as $sm): ?>
                        <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm" style="background:<?= $sm['color'] ?>"></span><?= $sm['label'] ?></span>
                    <?php endforeach; ?>
                    <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm meter-over"></span>Over budget · taken from Savings</span>
                </div>
            </div>
            <?php if (!$envelopes): ?>
                <p class="text-gray-500">No categories have a budget this month — all spending is coming out of Savings.</p>
            <?php endif; ?>
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                <?php foreach ($envelopes as $env): $sm = $status_meta[$env['status']]; ?>
                    <div class="p-4 rounded-xl border border-gray-100 bg-[#fbfcfa]">
                        <div class="flex items-center justify-between mb-2">
                            <span class="flex items-center gap-2 font-bold text-[#2c4219]">
                                <span class="w-2.5 h-2.5 rounded-full" style="background:<?= $env['color'] ?>"></span><?= h($env['name']) ?>
                            </span>
                            <span class="text-xs font-bold px-2 py-0.5 rounded-md flex items-center gap-1" style="background:<?= $sm['bg'] ?>;color:<?= $sm['text'] ?>"><?= $sm['icon'] ?> <?= $sm['label'] ?></span>
                        </div>
                        <?= meter_html($env['allocated'], $env['spent'], $sm['color']) ?>
                        <div class="flex justify-between mt-2 text-sm">
                            <span class="text-gray-600"><span class="font-bold text-[#191919]"><?= peso($env['spent']) ?></span> of <?= peso($env['allocated']) ?> · <?= round($env['pct']) ?>%</span>
                            <span class="font-bold" style="color:<?= $env['remaining'] < 0 ? '#b3261e' : '#006c10' ?>">
                                <?= $env['remaining'] < 0 ? peso(abs($env['remaining'])) . ' over · from Savings' : peso($env['remaining']) . ' left' ?>
                            </span>
                        </div>
                    </div>
                <?php endforeach; ?>

                <?php if ($unbudgeted_spent > 0): ?>
                    <div class="p-4 rounded-xl border border-dashed border-[#9c9c9c] bg-[#f7f7f7]">
                        <div class="flex items-center justify-between mb-2">
                            <span class="flex items-center gap-2 font-bold text-[#2c4219]">
                                <span class="w-2.5 h-2.5 rounded-full" style="background:<?= $other_color ?>"></span><?= h($cat_names[$misc_cat_id]) ?>
                            </span>
                            <span class="text-xs font-bold px-2 py-0.5 rounded-md bg-[#e9f5ea] text-[#006c10]">Paid from Savings</span>
                        </div>
                        <div class="text-sm text-gray-600 mb-1">No budget — <span class="font-bold text-[#191919]"><?= peso($unbudgeted_spent) ?></span> taken from Savings</div>
                        <div class="text-xs text-gray-500">
                            <?php $parts = []; foreach ($unbudgeted_breakdown as $n => $a) { $parts[] = h($n) . ' ' . peso($a); } echo implode(' · ', $parts); ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- Charts Grid -->
        <div class="no-print grid grid-cols-1 lg:grid-cols-5 gap-8 mb-8">
            <div class="lg:col-span-2 bg-white p-6 rounded-2xl shadow-md border border-[#cbd5c1]">
                <h3 class="font-bold text-lg text-[#2c4219] mb-1">Where the Budget Goes</h3>
                <p class="text-xs text-gray-500 mb-4">Share of the <?= peso($total_budget_limit) ?> budget per category</p>
                <div class="h-72"><canvas id="pieChart" aria-label="Budget allocation by category"></canvas></div>
            </div>
            <div class="lg:col-span-3 bg-white p-6 rounded-2xl shadow-md border border-[#cbd5c1]">
                <h3 class="font-bold text-lg text-[#2c4219] mb-1">Budget vs Actual Spent</h3>
                <div class="flex flex-wrap gap-4 text-xs text-gray-600 mb-4">
                    <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm bg-[#d5ddcf]"></span>Budget</span>
                    <?php foreach (array_diff_key($status_meta, ['full' => 1]) as $sm): ?>
                        <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm" style="background:<?= $sm['color'] ?>"></span>Spent · <?= $sm['label'] ?></span>
                    <?php endforeach; ?>
                    <?php if ($overspent_total > 0): ?>
                        <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm meter-over"></span>Over budget · taken from Savings</span>
                    <?php endif; ?>
                    <?php if ($unbudgeted_spent > 0): ?>
                        <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm savings-stripe"></span>Other · paid from Savings</span>
                    <?php endif; ?>
                </div>
                <div style="height: <?= max(240, (count($envelopes) + ($unbudgeted_spent > 0 ? 1 : 0)) * 58) ?>px"><canvas id="barChart" aria-label="Budget versus spent per category"></canvas></div>
            </div>
        </div>

        <!-- Category Breakdown Table -->
        <div class="no-print bg-white p-6 rounded-2xl shadow-md border border-[#cbd5c1] mb-8 overflow-x-auto">
            <h3 class="font-bold text-lg text-[#2c4219] mb-4">Category Budget Breakdown</h3>
            <table class="w-full text-left border-collapse whitespace-nowrap">
                <thead>
                    <tr class="bg-[#dcedc8] text-[#2c4219]">
                        <th class="p-3.5 rounded-l-lg">Category</th>
                        <th class="p-3.5">Budget Amount</th>
                        <th class="p-3.5">Amount Spent</th>
                        <th class="p-3.5">Remaining / Unused</th>
                        <th class="p-3.5 w-48">% Used</th>
                        <th class="p-3.5 rounded-r-lg">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <?php foreach ($envelopes as $env): $sm = $status_meta[$env['status']]; ?>
                    <tr class="hover:bg-gray-50 transition">
                        <td class="p-3.5 font-bold text-[#2c4219]"><span class="inline-block w-2.5 h-2.5 rounded-full mr-2" style="background:<?= $env['color'] ?>"></span><?= h($env['name']) ?></td>
                        <td class="p-3.5"><?= peso($env['allocated']) ?></td>
                        <td class="p-3.5 text-[#c62828] font-semibold"><?= peso($env['spent']) ?></td>
                        <td class="p-3.5 font-bold <?= $env['remaining'] < 0 ? 'text-[#c62828]' : 'text-[#2e7d32]' ?>"><?= peso($env['remaining']) ?><?php if ($env['remaining'] < 0): ?> <span class="text-[11px] font-semibold text-gray-500">(from Savings)</span><?php endif; ?></td>
                        <td class="p-3.5">
                            <div class="flex items-center gap-2"><div class="flex-1"><?= meter_html($env['allocated'], $env['spent'], $sm['color']) ?></div><span class="text-xs font-bold w-10 text-right"><?= round($env['pct']) ?>%</span></div>
                        </td>
                        <td class="p-3.5"><span class="px-2.5 py-1 rounded-md text-xs font-bold" style="background:<?= $sm['bg'] ?>;color:<?= $sm['text'] ?>"><?= $sm['icon'] ?> <?= $sm['label'] ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if ($unbudgeted_spent > 0): ?>
                    <tr class="bg-[#f7f7f7]">
                        <td class="p-3.5 font-bold text-[#2c4219]"><span class="inline-block w-2.5 h-2.5 rounded-full mr-2" style="background:<?= $other_color ?>"></span><?= h($cat_names[$misc_cat_id]) ?></td>
                        <td class="p-3.5 text-gray-500">No budget</td>
                        <td class="p-3.5 text-[#c62828] font-semibold"><?= peso($unbudgeted_spent) ?></td>
                        <td class="p-3.5 text-gray-500">—</td>
                        <td class="p-3.5 text-xs text-gray-500">Deducted from Savings</td>
                        <td class="p-3.5"><span class="bg-[#e9f5ea] text-[#006c10] px-2.5 py-1 rounded-md text-xs font-bold">From Savings</span></td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Expense Log -->
        <div class="no-print bg-white p-6 rounded-2xl shadow-md border border-[#cbd5c1] mb-8 overflow-x-auto">
            <div class="flex flex-col sm:flex-row justify-between items-center mb-6 gap-4">
                <h3 class="font-bold text-lg text-[#2c4219]">Expense Log for <?= month_label($active_month) ?></h3>

                <form method="GET" class="filter-bar flex items-center gap-2">
                    <input type="hidden" name="month" value="<?= h($active_month) ?>">
                    <select name="category_filter" onchange="this.form.submit()" class="p-2 border border-[#cbd5c1] rounded-lg text-sm bg-white font-medium focus:outline-none">
                        <option value="">All Categories</option>
                        <?php foreach ($expense_categories as $cat): ?>
                            <option value="<?= (int)$cat['id'] ?>" <?= $category_filter === (int)$cat['id'] ? 'selected' : '' ?>><?= h($cat['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($category_filter !== ''): ?>
                        <a href="index.php?month=<?= urlencode($active_month) ?>" class="bg-gray-100 hover:bg-gray-200 text-gray-700 font-semibold px-3 py-2 rounded-lg text-xs transition">Reset</a>
                    <?php endif; ?>
                </form>
            </div>

            <table class="w-full text-left border-collapse whitespace-nowrap">
                <thead>
                    <tr class="bg-[#dcedc8] text-[#2c4219]">
                        <th class="p-3.5 rounded-l-lg">Date</th>
                        <th class="p-3.5">Title</th>
                        <th class="p-3.5">Category</th>
                        <th class="p-3.5">Amount</th>
                        <th class="p-3.5 text-right rounded-r-lg">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <?php foreach ($expenses as $e):
                        $from_sav = !isset($envelopes[(int)$e['category_id']]);
                        $edit_data = ['id' => (int)$e['id'], 'title' => $e['title'], 'amount' => (float)$e['amount'],
                                      'category_id' => (int)$e['category_id'], 'expense_date' => $e['expense_date'],
                                      'original_category_id' => $e['original_category_id'] !== null ? (int)$e['original_category_id'] : null];
                    ?>
                    <tr class="hover:bg-gray-50 transition">
                        <td class="p-3.5 text-gray-600"><?= h($e['expense_date']) ?></td>
                        <td class="p-3.5 font-medium text-gray-800"><?= h($e['title']) ?></td>
                        <td class="p-3.5 text-gray-600">
                            <?= h($e['category_name']) ?>
                            <?php if (!empty($e['original_category_name'])): ?>
                                <span class="text-xs text-gray-400">(entered as <?= h($e['original_category_name']) ?>)</span>
                            <?php endif; ?>
                            <?php if ($from_sav): ?>
                                <span class="ml-1 bg-[#e9f5ea] text-[#006c10] px-2 py-0.5 rounded text-[11px] font-bold">From Savings</span>
                            <?php endif; ?>
                        </td>
                        <td class="p-3.5 font-bold text-[#c62828]"><?= peso($e['amount']) ?></td>
                        <td class="p-3.5 text-right space-x-2">
                            <button onclick="openEditModal(<?= h(js($edit_data)) ?>)" class="bg-gray-100 hover:bg-gray-200 text-gray-700 px-3 py-1.5 rounded-lg text-xs font-bold transition">✏️ Edit</button>
                            <form method="POST" class="inline" data-confirm="&quot;<?= h($e['title']) ?>&quot; (<?= peso($e['amount']) ?>) will be removed<?= $from_sav ? ' and refunded to your Savings' : ' and the amount returned to its envelope' ?>." data-confirm-title="Delete this expense?" data-confirm-ok="Delete" data-confirm-tone="danger">
                                <input type="hidden" name="action" value="delete_expense">
                                <input type="hidden" name="expense_id" value="<?= (int)$e['id'] ?>">
                                <button type="submit" class="bg-[#c62828] hover:bg-red-700 text-white px-3 py-1.5 rounded-lg text-xs font-bold transition">🗑️ Delete</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$expenses): ?>
                        <tr><td colspan="5" class="text-center py-6 text-gray-500 font-medium">No expenses recorded matching your filter.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <!-- Income log -->
    <div class="no-print bg-white p-6 rounded-2xl shadow-md border border-[#cbd5c1] mb-8 overflow-x-auto">
        <div class="flex items-center justify-between mb-4">
            <h3 class="font-bold text-lg text-[#2c4219]">Income for <?= month_label($active_month) ?></h3>
            <span class="text-sm font-bold text-[#0288d1]"><?= peso($total_income) ?></span>
        </div>
        <?php if ($income_rows): ?>
            <table class="w-full text-left border-collapse whitespace-nowrap">
                <tbody class="divide-y divide-gray-100">
                    <?php foreach ($income_rows as $inc): ?>
                        <tr class="hover:bg-gray-50 transition">
                            <td class="p-3 text-gray-600 w-32"><?= h($inc['income_date']) ?></td>
                            <td class="p-3 font-medium text-gray-800"><?= h($inc['title']) ?></td>
                            <td class="p-3 font-bold text-[#0288d1]"><?= peso($inc['amount']) ?></td>
                            <td class="p-3 text-right">
                                <form method="POST" class="inline" data-confirm="&quot;<?= h($inc['title']) ?>&quot; (<?= peso($inc['amount']) ?>) will be removed from <?= month_label($active_month) ?>'s income." data-confirm-title="Delete this income?" data-confirm-ok="Delete" data-confirm-tone="danger">
                                    <input type="hidden" name="action" value="delete_income">
                                    <input type="hidden" name="income_id" value="<?= (int)$inc['id'] ?>">
                                    <button type="submit" class="bg-gray-100 hover:bg-red-50 hover:text-[#c62828] text-gray-600 px-3 py-1.5 rounded-lg text-xs font-bold transition">🗑️ Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="text-sm text-gray-500">No income logged for this month yet. Use <strong>+ Log Income</strong> so the budget can be checked against it.</p>
        <?php endif; ?>
    </div>

    <!-- Dedicated Clean Printable Table Report Layout -->
    <div class="print-report-container">
        <h2 style="font-size: 20px; font-weight: bold; margin-bottom: 5px;">Monthly Budget & Expense Report</h2>
        <p style="margin-bottom: 15px; color: #555;">Month: <strong><?= month_label($active_month) ?></strong></p>

        <h3 style="font-size: 14px; font-weight: bold; margin-bottom: 5px;">Financial Summary</h3>
        <table>
            <tr>
                <th>Total Income / Inflow</th>
                <th>Total Budget Limit</th>
                <th>Added to Savings (this month)</th>
                <th>Overall Savings</th>
                <th>Total Spent</th>
                <th>Category Envelopes Left</th>
            </tr>
            <tr>
                <td><?= peso($total_income) ?></td>
                <td><?= peso($total_budget_limit) ?></td>
                <td><?= peso($sav_month['added']) ?></td>
                <td><?= peso($sav_overall['balance']) ?></td>
                <td><?= peso($total_spent) ?></td>
                <td><?= peso($remaining_category_funds) ?></td>
            </tr>
        </table>

        <h3 style="font-size: 14px; font-weight: bold; margin-bottom: 5px;">Category Breakdown</h3>
        <table>
            <tr>
                <th>Category</th>
                <th>Budget Allocated</th>
                <th>Amount Spent</th>
                <th>Remaining / Unused</th>
                <th>% Used</th>
                <th>Status</th>
            </tr>
            <?php foreach ($envelopes as $env): ?>
                <tr>
                    <td><?= h($env['name']) ?></td>
                    <td><?= peso($env['allocated']) ?></td>
                    <td><?= peso($env['spent']) ?></td>
                    <td><?= peso($env['remaining']) ?><?= $env['remaining'] < 0 ? ' (from Savings)' : '' ?></td>
                    <td><?= round($env['pct']) ?>%</td>
                    <td><?= $status_meta[$env['status']]['label'] ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($unbudgeted_spent > 0): ?>
                <tr>
                    <td><?= h($cat_names[$misc_cat_id]) ?> (no budget)</td>
                    <td>—</td>
                    <td><?= peso($unbudgeted_spent) ?></td>
                    <td>—</td>
                    <td>—</td>
                    <td>Deducted from Savings</td>
                </tr>
            <?php endif; ?>
        </table>

        <?php if ($alerts): ?>
            <h3 style="font-size: 14px; font-weight: bold; margin-bottom: 5px;">Alerts</h3>
            <table>
                <?php foreach ($alerts as [$level, $title, $msg]): ?>
                    <tr><td><strong><?= h($title) ?></strong> — <?= h($msg) ?></td></tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>

        <h3 style="font-size: 14px; font-weight: bold; margin-bottom: 5px;">Expense Log</h3>
        <table>
            <tr>
                <th>Date</th>
                <th>Title</th>
                <th>Category</th>
                <th>Amount</th>
            </tr>
            <?php foreach ($expenses as $e): ?>
                <tr>
                    <td><?= h($e['expense_date']) ?></td>
                    <td><?= h($e['title']) ?></td>
                    <td><?= h($e['category_name']) ?><?= !empty($e['original_category_name']) ? ' (entered as ' . h($e['original_category_name']) . ')' : '' ?><?= !isset($envelopes[(int)$e['category_id']]) ? ' — from Savings' : '' ?></td>
                    <td><?= peso($e['amount']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>

    <!-- In-app confirm / alert dialog (replaces the browser's "localhost says" boxes) -->
    <div id="appDialog" class="hidden fixed inset-0 z-[70] bg-black/50 backdrop-blur-sm items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="appDialogTitle">
        <div class="bg-white w-full max-w-sm rounded-2xl shadow-2xl overflow-hidden">
            <div class="p-6">
                <div class="flex items-start gap-3">
                    <span id="appDialogIcon" class="shrink-0 w-10 h-10 rounded-full flex items-center justify-center text-white font-bold"></span>
                    <div class="flex-1 min-w-0">
                        <h3 id="appDialogTitle" class="text-lg font-bold text-[#191919]"></h3>
                        <p id="appDialogMessage" class="text-sm text-gray-600 mt-1"></p>
                    </div>
                </div>
                <dl id="appDialogDetails" class="hidden mt-4 rounded-xl bg-gray-50 border border-gray-100 divide-y divide-gray-100 text-sm"></dl>
                <p id="appDialogNote" class="hidden mt-3 text-xs font-semibold rounded-lg px-3 py-2"></p>
            </div>
            <div class="flex gap-3 px-6 py-4 bg-gray-50 border-t border-gray-100">
                <button type="button" id="appDialogCancel" class="flex-1 bg-white border border-gray-300 hover:bg-gray-100 text-gray-700 font-bold py-2.5 rounded-xl transition">Cancel</button>
                <button type="button" id="appDialogOk" class="flex-1 text-white font-bold py-2.5 rounded-xl transition shadow">OK</button>
            </div>
        </div>
    </div>

    <!-- Modals -->
    <div id="modalCopyBudget" class="modal-overlay hidden fixed inset-0 z-50 bg-black/50 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-md rounded-2xl shadow-xl p-6 relative">
            <span onclick="closeModal('modalCopyBudget')" class="absolute top-4 right-4 text-2xl font-bold text-gray-400 hover:text-gray-600 cursor-pointer">&times;</span>
            <h3 class="text-xl font-bold text-[#2c4219] mb-4 border-b border-[#dcedc8] pb-3">Copy Budget Setup</h3>
            <form method="POST">
                <input type="hidden" name="action" value="copy_specific_budget">
                <input type="hidden" name="target_month" value="<?= h($active_month) ?>">

                <div class="mb-4">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Target Month</label>
                    <input type="text" value="<?= month_label($active_month) ?>" disabled class="w-full p-3 bg-gray-100 border border-gray-200 rounded-xl text-gray-500 font-bold">
                </div>

                <div class="mb-6">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Copy Budget From Previous Month:</label>
                    <select name="source_month" required class="w-full p-3 border border-[#bac7b5] rounded-xl font-medium focus:ring-2 focus:ring-[#2c4219] focus:outline-none">
                        <option value="">Select Source Month...</option>
                        <?php foreach ($available_budgets as $b): ?>
                            <?php if ($b['budget_month'] !== $active_month): ?>
                                <option value="<?= h($b['budget_month']) ?>"><?= month_label($b['budget_month']) ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </div>

                <button type="submit" class="w-full bg-[#2c4219] hover:bg-[#485c35] text-white font-bold p-3.5 rounded-xl transition shadow">Apply Budget Blueprint</button>
            </form>
        </div>
    </div>

    <div id="modalIncome" class="modal-overlay hidden fixed inset-0 z-50 bg-black/50 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-md rounded-2xl shadow-xl p-6 relative">
            <span onclick="closeModal('modalIncome')" class="absolute top-4 right-4 text-2xl font-bold text-gray-400 hover:text-gray-600 cursor-pointer">&times;</span>
            <h3 class="text-xl font-bold text-[#2c4219] mb-4 border-b border-[#dcedc8] pb-3">Log Cash Inflow / Income</h3>
            <form method="POST">
                <input type="hidden" name="action" value="add_income">
                <div class="mb-4">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Income Source / Title</label>
                    <input type="text" name="title" placeholder="e.g. Salary, Freelance" required class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none">
                </div>
                <div class="mb-4">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Amount (₱)</label>
                    <input type="number" step="0.01" min="0.01" name="amount" required class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none">
                </div>
                <div class="mb-6">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Date Received</label>
                    <input type="date" name="income_date" value="<?= $date_max ?>" min="<?= $date_min ?>" max="<?= $date_max ?>" required class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none">
                </div>
                <button type="submit" class="w-full bg-[#2c4219] hover:bg-[#485c35] text-white font-bold p-3.5 rounded-xl transition shadow">Save Income</button>
            </form>
        </div>
    </div>

    <div id="modalBudget" class="modal-overlay hidden fixed inset-0 z-50 bg-black/50 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-xl rounded-2xl shadow-xl p-6 relative max-h-[90vh] overflow-y-auto">
            <span onclick="closeModal('modalBudget')" class="absolute top-4 right-4 text-2xl font-bold text-gray-400 hover:text-gray-600 cursor-pointer">&times;</span>
            <h3 class="text-xl font-bold text-[#2c4219] mb-4 border-b border-[#dcedc8] pb-3">Set Monthly Budget</h3>
            <form method="POST">
                <input type="hidden" name="action" value="set_budget">
                <input type="hidden" name="budget_month" value="<?= h($active_month) ?>">

                <div class="mb-4">
                    <label class="block text-sm font-bold text-[#2c4219] mb-1">Total Monthly Budget (₱)</label>
                    <input type="number" step="0.01" min="1" id="masterTotalBudget" name="total_budget" value="<?= $has_budget ? $total_budget_limit : $total_income ?>" placeholder="e.g. 25000" oninput="calculatePercentages()" required class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none font-bold text-lg">
                    <?php if ($total_income > 0): ?>
                        <p class="text-xs text-blue-600 mt-1">💡 Tip: Auto-populated with your total logged income of <?= peso($total_income) ?>.</p>
                    <?php endif; ?>
                </div>

                <div class="bg-[#e8f5e9] p-4 rounded-xl mb-4">
                    <strong class="text-[#2c4219] block mb-1">Allocate Amounts to Categories</strong>
                    <p class="text-xs text-gray-600 mb-3">Remaining unassigned funds will automatically go into your <strong>Savings</strong>. Expenses in a category left at ₱0 are filed under <strong><?= h($cat_names[$misc_cat_id]) ?></strong> and paid from Savings.</p>

                    <div class="space-y-3">
                        <?php foreach ($budget_categories as $cat):
                            $val   = $allocations[(int)$cat['id']] ?? 0.00;
                            $spent = $spent_by_origin[(int)$cat['id']] ?? 0;
                        ?>
                            <div class="allocation-row bg-white p-3 rounded-lg border border-gray-100 shadow-sm" data-spent="<?= $spent ?>">
                              <div class="flex items-center justify-between">
                                <span class="text-sm font-semibold text-gray-800 flex flex-col">
                                    <span class="flex items-center gap-2"><span class="w-2.5 h-2.5 rounded-full" style="background:<?= $cat_colors[(int)$cat['id']] ?>"></span><?= h($cat['name']) ?></span>
                                    <?php if ($spent > 0): ?><span class="text-[11px] font-medium text-gray-500 ml-[18px]">Spent so far: <?= peso($spent) ?></span><?php endif; ?>
                                </span>
                                <div class="flex items-center gap-3">
                                    <div class="relative flex items-center">
                                        <span class="absolute left-3 font-bold text-gray-500">₱</span>
                                        <input type="number" step="0.01" name="allocations[<?= (int)$cat['id'] ?>]" class="alloc-amount w-32 pl-7 pr-3 py-1.5 border border-gray-300 rounded-lg text-right font-medium focus:outline-none" value="<?= number_format($val, 2, '.', '') ?>" min="0" oninput="validateInput(this); calculatePercentages();">
                                    </div>
                                    <span class="percent-badge w-14 text-right font-bold text-[#0288d1] text-sm" id="percent_<?= (int)$cat['id'] ?>">0.0%</span>
                                </div>
                              </div>
                              <p class="alloc-note hidden text-[11px] font-semibold mt-1.5"></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div id="allocationSummary" class="text-right mb-4">
                    <div class="text-sm font-bold text-gray-600">Allocated: ₱0.00 / ₱0.00</div>
                </div>

                <button type="submit" id="saveBudgetBtn" disabled class="w-full bg-[#2c4219] hover:bg-[#485c35] disabled:bg-gray-400 text-white font-bold p-3.5 rounded-xl transition shadow">Save Budget</button>
            </form>
        </div>
    </div>

    <?php
    /** Category <option>s for the expense forms, labelled with what's left / where the money comes from. */
    function expense_category_options($expense_categories, $envelopes, $misc_cat_id) {
        $budgeted = ''; $unbudgeted = '';
        foreach ($expense_categories as $cat) {
            $cid  = (int)$cat['id'];
            $name = $cat['name'];
            if (isset($envelopes[$cid])) {
                $r = $envelopes[$cid]['remaining'];
                $label = $name . ' — ' . ($r < 0 ? peso(abs($r)) . ' over' : peso($r) . ' left');
                $budgeted .= '<option value="' . $cid . '" data-name="' . h($name) . '">' . h($label) . '</option>';
            } else {
                $unbudgeted .= '<option value="' . $cid . '" data-name="' . h($name) . '">' . h($name) . '</option>';
            }
        }
        $out = '';
        if ($budgeted)   $out .= '<optgroup label="Budgeted this month">' . $budgeted . '</optgroup>';
        if ($unbudgeted) $out .= '<optgroup label="No budget — paid from Savings">' . $unbudgeted . '</optgroup>';
        return $out;
    }
    $cat_options = expense_category_options($expense_categories, $envelopes, $misc_cat_id);
    ?>

    <div id="modalExpense" class="modal-overlay hidden fixed inset-0 z-50 bg-black/50 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-md rounded-2xl shadow-xl p-6 relative">
            <span onclick="closeModal('modalExpense')" class="absolute top-4 right-4 text-2xl font-bold text-gray-400 hover:text-gray-600 cursor-pointer">&times;</span>
            <h3 class="text-xl font-bold text-[#2c4219] mb-4 border-b border-[#dcedc8] pb-3">Record Expense</h3>
            <form method="POST" onsubmit="return handleExpenseSubmit(event, this)">
                <input type="hidden" name="action" value="add_expense">

                <div class="mb-4">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Expense Title</label>
                    <input type="text" name="title" pattern=".*\S+.*" required class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none">
                </div>
                <div class="mb-4">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Amount (₱)</label>
                    <input type="number" step="0.01" min="0.01" name="amount" oninput="validateInput(this); updateCategoryHint(this.form)" required class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none">
                </div>
                <div class="mb-4">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Category</label>
                    <select name="category_id" required onchange="updateCategoryHint(this.form)" class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none bg-white">
                        <option value="">Select Category...</option>
                        <?= $cat_options ?>
                    </select>
                    <p class="category-hint text-xs font-semibold mt-1.5 hidden"></p>
                </div>
                <div class="mb-6">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Date</label>
                    <input type="date" name="expense_date" value="<?= $date_max ?>" min="<?= $date_min ?>" max="<?= $date_max ?>" required onchange="updateCategoryHint(this.form)" class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none">
                    <p class="text-xs text-gray-500 mt-1">Only dates in <?= month_label($active_month) ?> up to <?= date('M j', strtotime($date_max)) ?> can be picked.</p>
                </div>

                <button type="submit" class="w-full bg-[#2c4219] hover:bg-[#485c35] text-white font-bold p-3.5 rounded-xl transition shadow">Deduct from Budget</button>
            </form>
        </div>
    </div>

    <div id="modalEditExpense" class="modal-overlay hidden fixed inset-0 z-50 bg-black/50 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-md rounded-2xl shadow-xl p-6 relative">
            <span onclick="closeModal('modalEditExpense')" class="absolute top-4 right-4 text-2xl font-bold text-gray-400 hover:text-gray-600 cursor-pointer">&times;</span>
            <h3 class="text-xl font-bold text-[#2c4219] mb-4 border-b border-[#dcedc8] pb-3">Edit Expense</h3>
            <form method="POST" id="editExpenseForm" onsubmit="return handleExpenseSubmit(event, this)">
                <input type="hidden" name="action" value="edit_expense">
                <input type="hidden" name="expense_id" id="edit_expense_id">

                <div class="mb-4">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Expense Title</label>
                    <input type="text" name="title" id="edit_title" pattern=".*\S+.*" required class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none">
                </div>
                <div class="mb-4">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Amount (₱)</label>
                    <input type="number" step="0.01" min="0.01" name="amount" id="edit_amount" oninput="validateInput(this); updateCategoryHint(this.form)" required class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none">
                </div>
                <div class="mb-4">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Category</label>
                    <select name="category_id" id="edit_category_id" required onchange="updateCategoryHint(this.form)" class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none bg-white">
                        <?= $cat_options ?>
                    </select>
                    <p class="category-hint text-xs font-semibold mt-1.5 hidden"></p>
                </div>
                <div class="mb-6">
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Date</label>
                    <input type="date" name="expense_date" id="edit_expense_date" min="<?= $date_min ?>" max="<?= $date_max ?>" required onchange="updateCategoryHint(this.form)" class="w-full p-3 border border-[#bac7b5] rounded-xl focus:ring-2 focus:ring-[#2c4219] focus:outline-none">
                    <p class="text-xs text-gray-500 mt-1">Only dates in <?= month_label($active_month) ?> up to <?= date('M j', strtotime($date_max)) ?> can be picked.</p>
                </div>

                <button type="submit" class="w-full bg-[#2c4219] hover:bg-[#485c35] text-white font-bold p-3.5 rounded-xl transition shadow">Update Expense</button>
            </form>
        </div>
    </div>

    <script>
        const envelopes      = <?= js((object)array_map(fn($e) => ['name' => $e['name'], 'allocated' => $e['allocated'], 'spent' => $e['spent']], $envelopes)) ?>;
        const activeMonth    = <?= js($active_month) ?>;
        const todayStr       = <?= js($today) ?>;
        const savingsBalance = <?= js(round($sav_overall['balance'], 2)) ?>;
        const miscName       = <?= js($cat_names[$misc_cat_id]) ?>;
        const peso = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
        let editingExpense = null; // original values of the expense being edited

        function openModal(id) {
            const el = document.getElementById(id);
            if (el) {
                el.classList.remove('hidden');
                el.classList.add('flex');
                if (id === 'modalBudget') { calculatePercentages(); }
            }
        }
        function closeModal(id) {
            const el = document.getElementById(id);
            if (el) {
                el.classList.remove('flex');
                el.classList.add('hidden');
            }
        }

        function openEditModal(expense) {
            editingExpense = expense;
            document.getElementById('edit_expense_id').value   = expense.id;
            document.getElementById('edit_title').value        = expense.title;
            document.getElementById('edit_amount').value       = expense.amount;
            // Show the category it was originally entered under (it gets re-checked on save).
            document.getElementById('edit_category_id').value  = expense.original_category_id ?? expense.category_id;
            document.getElementById('edit_expense_date').value = expense.expense_date;
            updateCategoryHint(document.getElementById('editExpenseForm'));
            openModal('modalEditExpense');
        }

        function toggleNotifications(e) {
            e.stopPropagation();
            const panel = document.getElementById('notifPanel');
            const open = panel.classList.toggle('hidden') === false;
            document.getElementById('notifBtn').setAttribute('aria-expanded', open);
        }
        document.addEventListener('click', (e) => {
            const wrap = document.getElementById('notifWrap');
            if (wrap && !wrap.contains(e.target)) document.getElementById('notifPanel').classList.add('hidden');
        });
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape') document.getElementById('notifPanel').classList.add('hidden'); });

        function validateInput(input) { if (input.value < 0) { input.value = 0; } }

        /** Works out what an expense would do to its envelope / to savings. */
        function assessExpense(form) {
            const amount = parseFloat(form.amount.value) || 0;
            const catId  = form.category_id.value;
            const date   = form.expense_date.value;
            if (!catId || !date) return null;
            if (date.slice(0, 7) !== activeMonth) return { kind: 'otherMonth' };

            // When editing, don't count the expense's old amount twice.
            const isEdit = form.id === 'editExpenseForm' && editingExpense;
            const env = envelopes[catId];
            if (env) {
                let spent = env.spent;
                if (isEdit && String(editingExpense.category_id) === catId && editingExpense.expense_date.slice(0, 7) === activeMonth) spent -= editingExpense.amount;
                const left = env.allocated - spent;
                const after = left - amount;
                // Anything over the budget is taken from Savings.
                let balance = savingsBalance;
                if (isEdit && !envelopes[editingExpense.category_id]) balance += editingExpense.amount; // was paid from Savings before
                const overNow = Math.max(0, env.spent - env.allocated);   // already covered by Savings
                const overAfter = Math.max(0, -after);
                const fromSavings = overAfter - overNow;                  // extra this expense would take (can be < 0 when editing down)
                return { kind: 'envelope', name: env.name, left, after, amount, fromSavings, balance, savingsAfter: balance - fromSavings };
            }
            let balance = savingsBalance;
            if (isEdit && !envelopes[editingExpense.category_id]) balance += editingExpense.amount;
            const sel = form.category_id;
            const name = sel.options[sel.selectedIndex].dataset.name || sel.options[sel.selectedIndex].text;
            return { kind: 'savings', name, balance, after: balance - amount, amount };
        }

        function updateCategoryHint(form) {
            const hint = form.querySelector('.category-hint');
            const a = assessExpense(form);
            if (!a || a.kind === 'otherMonth') { hint.classList.add('hidden'); return; }
            hint.classList.remove('hidden');
            if (a.kind === 'envelope') {
                if (a.after < 0) {
                    hint.style.color = '#b3261e';
                    hint.textContent = `✕ This puts ${a.name} ${peso.format(-a.after)} over budget — ${peso.format(Math.max(0, a.fromSavings))} would come from Savings (${peso.format(a.savingsAfter)} left).`;
                } else {
                    hint.style.color = '#006c10';
                    hint.textContent = `✓ ${a.name} will have ${peso.format(a.after)} left.`;
                }
            } else {
                hint.style.color = a.after < 0 ? '#b3261e' : '#8a5a00';
                const filed = a.name === miscName ? '' : ` Filed under ${miscName}.`;
                hint.textContent = `! No budget for ${a.name} — paid from Savings.${filed} Savings after: ${peso.format(a.after)}.`;
            }
        }

        /* ---------- In-app dialog ---------- */
        const toneStyles = {
            danger:  { bg: '#dc3c3d', icon: '✕', ok: '#c62828' },
            warning: { bg: '#f2a600', icon: '!', ok: '#2c4219' },
            savings: { bg: '#008a17', icon: '₱', ok: '#2c4219' },
            info:    { bg: '#257de0', icon: 'i', ok: '#2c4219' },
        };
        /**
         * Shows the app's own dialog. Resolves true (OK) or false (Cancel / Esc / click outside).
         * opts: { tone, title, message, details: [[label, value, color?]], note, noteTone, okText, cancelText, alertOnly }
         */
        function appDialog(opts) {
            const dlg = document.getElementById('appDialog');
            const t = toneStyles[opts.tone] || toneStyles.info;
            const icon = document.getElementById('appDialogIcon');
            icon.style.background = t.bg;
            icon.textContent = t.icon;
            document.getElementById('appDialogTitle').textContent = opts.title || '';
            document.getElementById('appDialogMessage').textContent = opts.message || '';

            const dl = document.getElementById('appDialogDetails');
            dl.innerHTML = '';
            (opts.details || []).forEach(([label, value, color]) => {
                const row = document.createElement('div');
                row.className = 'flex justify-between gap-3 px-4 py-2';
                const dt = document.createElement('dt'); dt.className = 'text-gray-500'; dt.textContent = label;
                const dd = document.createElement('dd'); dd.className = 'font-bold text-right'; dd.textContent = value;
                if (color) dd.style.color = color;
                row.append(dt, dd);
                dl.append(row);
            });
            dl.classList.toggle('hidden', !(opts.details || []).length);

            const note = document.getElementById('appDialogNote');
            note.classList.toggle('hidden', !opts.note);
            note.textContent = opts.note || '';
            const nt = opts.noteTone === 'danger' ? ['#fdecec', '#b3261e'] : ['#fff6e0', '#8a5a00'];
            note.style.background = nt[0]; note.style.color = nt[1];

            const ok = document.getElementById('appDialogOk');
            const cancel = document.getElementById('appDialogCancel');
            ok.textContent = opts.okText || 'OK';
            ok.style.background = t.ok;
            cancel.textContent = opts.cancelText || 'Cancel';
            cancel.classList.toggle('hidden', !!opts.alertOnly);

            dlg.classList.remove('hidden'); dlg.classList.add('flex');
            ok.focus();

            return new Promise((resolve) => {
                const close = (result) => {
                    dlg.classList.add('hidden'); dlg.classList.remove('flex');
                    ok.onclick = cancel.onclick = dlg.onclick = null;
                    document.removeEventListener('keydown', onKey);
                    resolve(result);
                };
                const onKey = (e) => { if (e.key === 'Escape') close(false); if (e.key === 'Enter') { e.preventDefault(); close(true); } };
                ok.onclick = () => close(true);
                cancel.onclick = () => close(false);
                dlg.onclick = (e) => { if (e.target === dlg) close(false); };
                document.addEventListener('keydown', onKey);
            });
        }

        /** Submits a form once (no double-saving if the button is clicked twice). */
        function submitOnce(form) {
            form.querySelectorAll('button[type="submit"]').forEach(b => { b.disabled = true; b.classList.add('opacity-60'); });
            form.submit();
        }

        function handleExpenseSubmit(event, form) {
            const d = form.expense_date.value;
            if (d > todayStr || d.slice(0, 7) !== activeMonth) {
                event.preventDefault();
                appDialog({ tone: 'warning', title: 'Pick another date', alertOnly: true, okText: 'Got it',
                    message: d > todayStr ? 'Expenses cannot be dated in the future.' : 'Please pick a date within the month you are viewing.' });
                return false;
            }
            const a = assessExpense(form);
            if (!a || a.kind === 'otherMonth') return true;

            let opts = null;
            if (a.kind === 'envelope' && a.after < 0 && a.fromSavings > 0) {
                const fromEnvelope = a.amount - a.fromSavings;
                opts = {
                    tone: 'danger', title: `This goes over the ${a.name} budget`,
                    message: `The part over budget will be taken from your Savings.`,
                    details: [
                        ['This expense', peso.format(a.amount)],
                        ['From the envelope', peso.format(fromEnvelope)],
                        ['From Savings', '− ' + peso.format(a.fromSavings), '#b3261e'],
                        ['Savings after', peso.format(a.savingsAfter), a.savingsAfter < 0 ? '#b3261e' : '#006c10'],
                    ],
                    note: a.savingsAfter < 0 ? 'This makes your overall savings negative.' : `${a.name} will be ${peso.format(-a.after)} over budget in total.`,
                    noteTone: a.savingsAfter < 0 ? 'danger' : 'warning',
                    okText: 'Record & use Savings',
                };
            } else if (a.kind === 'savings') {
                const isMisc = a.name === miscName;
                const filed = isMisc ? '' : ` It will be filed under ${miscName}.`;
                opts = {
                    tone: 'savings', title: isMisc ? `${miscName} is paid from Savings` : `No budget for ${a.name}`,
                    message: `This expense will be paid from your Savings.${filed}`,
                    details: [
                        ['Savings now', peso.format(a.balance)],
                        ['This expense', '− ' + peso.format(a.amount)],
                        ['Savings after', peso.format(a.after), a.after < 0 ? '#b3261e' : '#006c10'],
                    ],
                    note: a.after < 0 ? 'This makes your overall savings negative.' : (isMisc ? '' : `Tip: give ${a.name} a budget in Edit Budget if this is a regular expense.`),
                    noteTone: a.after < 0 ? 'danger' : 'warning',
                    okText: 'Pay from Savings',
                };
            }
            if (!opts) return true;

            event.preventDefault();
            appDialog(opts).then(ok => { if (ok) submitOnce(form); });
            return false;
        }

        // Forms with data-confirm (deletes) ask first; every form is protected from double-submits.
        document.addEventListener('submit', (e) => {
            const form = e.target;
            if (e.defaultPrevented) return;
            if (form.dataset.confirm) {
                e.preventDefault();
                appDialog({ tone: form.dataset.confirmTone || 'warning', title: form.dataset.confirmTitle || 'Are you sure?',
                            message: form.dataset.confirm, okText: form.dataset.confirmOk || 'OK' })
                    .then(ok => { if (ok) submitOnce(form); });
                return;
            }
            form.querySelectorAll('button[type="submit"]').forEach(b => { b.disabled = true; b.classList.add('opacity-60'); });
        });

        function calculatePercentages() {
            const totalBudgetInput = document.getElementById('masterTotalBudget');
            if (!totalBudgetInput) return;
            validateInput(totalBudgetInput);
            const totalBudget = parseFloat(totalBudgetInput.value) || 0;
            let totalAllocated = 0;

            document.querySelectorAll('.alloc-amount').forEach(input => {
                validateInput(input);
                const amount = parseFloat(input.value) || 0;
                totalAllocated += amount;
                const row = input.closest('.allocation-row');
                const note = row && row.querySelector('.alloc-note');
                const spent = row ? parseFloat(row.dataset.spent) || 0 : 0;
                if (note) {
                    if (spent > 0 && amount === 0) {
                        note.textContent = `No budget: the ${peso.format(spent)} already spent will be paid from Savings.`;
                        note.style.color = '#8a5a00'; note.classList.remove('hidden');
                    } else if (spent > amount) {
                        note.textContent = `Below what's already spent (${peso.format(spent)}) — the extra ${peso.format(spent - amount)} will be taken from Savings.`;
                        note.style.color = '#b3261e'; note.classList.remove('hidden');
                    } else {
                        note.classList.add('hidden');
                    }
                }
                const matchId = input.name.match(/\d+/);
                if (matchId) {
                    const badge = document.getElementById('percent_' + matchId[0]);
                    if (badge) badge.innerText = (totalBudget > 0 && amount > 0) ? ((amount / totalBudget) * 100).toFixed(1) + '%' : '0.0%';
                }
            });

            const summaryDiv = document.getElementById('allocationSummary');
            const btn = document.getElementById('saveBudgetBtn');

            if (totalBudget > 0) {
                const leftover = totalBudget - totalAllocated;
                const color = leftover < 0 ? 'text-[#c62828]' : 'text-[#2e7d32]';
                const text = leftover < 0 ? 'Over Allocated: ' + peso.format(Math.abs(leftover)) : 'Auto Savings: ' + peso.format(leftover);
                summaryDiv.innerHTML = `
                    <div class="text-sm font-bold text-gray-700">Allocated: ${peso.format(totalAllocated)} / ${peso.format(totalBudget)}</div>
                    <div class="text-xs font-bold ${color} mt-1">${text}</div>`;
                btn.disabled = totalAllocated > totalBudget;
            } else {
                summaryDiv.innerHTML = '<div class="text-sm font-bold text-gray-500">Allocated: ₱0.00 / ₱0.00</div>';
                btn.disabled = true;
            }
        }

        window.addEventListener('DOMContentLoaded', () => {
            calculatePercentages();
            // Auto-dismiss pop-up notifications (errors stay until closed).
            document.querySelectorAll('#toastStack .toast[data-sticky="0"]').forEach((t, i) => {
                setTimeout(() => t.remove(), 8000 + i * 1500);
            });
        });

        <?php if ($has_budget && ($envelopes || $unbudgeted_spent > 0)):
            $other_label = 'Other (' . $cat_names[$misc_cat_id] . ')';
            $bar_labels = array_values(array_column($envelopes, 'name'));
            $bar_budget = array_values(array_column($envelopes, 'allocated'));
            $bar_spent  = array_values(array_column($envelopes, 'spent'));
            $bar_pct    = array_values(array_map(fn($e) => round($e['pct']), $envelopes));
            $bar_colors = array_values(array_map(fn($e) => $status_meta[$e['status']]['color'], $envelopes));
            $bar_within = array_values(array_map(fn($e) => min($e['spent'], $e['allocated']), $envelopes));
            $bar_over   = array_values(array_map(fn($e) => max(0, $e['spent'] - $e['allocated']), $envelopes));
            if ($unbudgeted_spent > 0) {
                $bar_labels[] = $other_label; $bar_budget[] = 0; $bar_spent[] = $unbudgeted_spent; $bar_pct[] = null; $bar_colors[] = 'SAVINGS';
                $bar_within[] = 0; $bar_over[] = $unbudgeted_spent;
            }
            $other_breakdown = [];
            foreach ($unbudgeted_breakdown as $n => $a) { $other_breakdown[] = $n . ': ' . peso($a); }
        ?>
        const pieLabels  = <?= js($pie_labels) ?>;
        const pieValues  = <?= js($pie_values) ?>;
        const pieColors  = <?= js($pie_colors) ?>;
        const barLabels  = <?= js($bar_labels) ?>;
        const barBudget  = <?= js($bar_budget) ?>;
        const barSpent   = <?= js($bar_spent) ?>;
        const barPct     = <?= js($bar_pct) ?>;         // null = "Other" row (no budget)
        const otherBreakdown = <?= js($other_breakdown) ?>;

        // Striped green fill for spending paid from Savings
        function savingsPattern() {
            const c = document.createElement('canvas'); c.width = c.height = 8;
            const g = c.getContext('2d');
            g.fillStyle = '#8fd19b'; g.fillRect(0, 0, 8, 8);
            g.strokeStyle = '#008a17'; g.lineWidth = 3;
            g.beginPath(); g.moveTo(-2, 10); g.lineTo(10, -2); g.moveTo(-2, 2); g.lineTo(2, -2); g.moveTo(6, 10); g.lineTo(10, 6); g.stroke();
            return g.createPattern(c, 'repeat');
        }
        const barColors  = <?= js($bar_colors) ?>.map(c => c === 'SAVINGS' ? savingsPattern() : c);
        const barWithin  = <?= js($bar_within) ?>;   // spent inside the budget
        const barOver    = <?= js($bar_over) ?>;     // spent above the budget -> taken from Savings

        // Red striped fill for the over-budget part (paid from Savings)
        function overPattern() {
            const c = document.createElement('canvas'); c.width = c.height = 8;
            const g = c.getContext('2d');
            g.fillStyle = '#f08b8c'; g.fillRect(0, 0, 8, 8);
            g.strokeStyle = '#dc3c3d'; g.lineWidth = 3;
            g.beginPath(); g.moveTo(-2, 10); g.lineTo(10, -2); g.moveTo(-2, 2); g.lineTo(2, -2); g.moveTo(6, 10); g.lineTo(10, 6); g.stroke();
            return g.createPattern(c, 'repeat');
        }
        const overFill  = overPattern();
        const overColors = barPct.map((p, i) => p === null ? barColors[i] : overFill);
        const totalBudgetVal = <?= js((float)$total_budget_limit) ?>;
        const compactPeso = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', notation: 'compact', maximumFractionDigits: 1 });

        Chart.register(ChartDataLabels);
        Chart.defaults.font.family = 'ui-sans-serif, system-ui, sans-serif';
        Chart.defaults.color = '#666666';

        // Total in the middle of the doughnut
        const centerText = {
            id: 'centerText',
            afterDraw(chart) {
                const { ctx, chartArea: { left, right, top, bottom } } = chart;
                const x = (left + right) / 2, y = (top + bottom) / 2;
                ctx.save();
                ctx.textAlign = 'center';
                ctx.fillStyle = '#666666';
                ctx.font = '600 11px ui-sans-serif, system-ui, sans-serif';
                ctx.fillText('TOTAL BUDGET', x, y - 10);
                ctx.fillStyle = '#191919';
                ctx.font = '700 16px ui-sans-serif, system-ui, sans-serif';
                ctx.fillText(peso.format(totalBudgetVal), x, y + 12);
                ctx.restore();
            }
        };

        new Chart(document.getElementById('pieChart'), {
            type: 'doughnut',
            data: { labels: pieLabels, datasets: [{ data: pieValues, backgroundColor: pieColors, borderColor: '#ffffff', borderWidth: 2, hoverOffset: 6 }] },
            options: {
                responsive: true, maintainAspectRatio: false, cutout: '62%',
                plugins: {
                    legend: {
                        position: 'right',
                        labels: {
                            usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 12, color: '#191919',
                            generateLabels: (chart) => chart.data.labels.map((l, i) => ({
                                text: `${l}  ${((pieValues[i] / totalBudgetVal) * 100).toFixed(0)}%`,
                                fillStyle: pieColors[i], strokeStyle: pieColors[i], pointStyle: 'circle',
                                hidden: !chart.getDataVisibility(i), index: i,
                            })),
                        },
                    },
                    datalabels: {
                        color: (ctx) => pieColors[ctx.dataIndex] === '#f2a600' ? '#0b0b0b' : '#ffffff',
                        font: { weight: 'bold', size: 11 },
                        formatter: (v) => { const p = (v / totalBudgetVal) * 100; return p >= 6 ? p.toFixed(0) + '%' : ''; },
                    },
                    tooltip: { callbacks: { label: (ctx) => ` ${ctx.label}: ${peso.format(ctx.parsed)} (${((ctx.parsed / totalBudgetVal) * 100).toFixed(1)}%)` } },
                },
            },
            plugins: [centerText],
        });

        new Chart(document.getElementById('barChart'), {
            type: 'bar',
            data: {
                labels: barLabels,
                datasets: [
                    { label: 'Budget', data: barBudget, stack: 'budget', backgroundColor: '#d5ddcf', borderRadius: 4, borderSkipped: 'start', barPercentage: 0.9, categoryPercentage: 0.72 },
                    { label: 'Spent within budget', data: barWithin, stack: 'spent', backgroundColor: barColors, borderRadius: 4, borderSkipped: false, barPercentage: 0.9, categoryPercentage: 0.72 },
                    { label: 'Over budget (from Savings)', data: barOver, stack: 'spent', backgroundColor: overColors, borderRadius: 4, borderSkipped: false, barPercentage: 0.9, categoryPercentage: 0.72 },
                ],
            },
            options: {
                indexAxis: 'y',
                responsive: true, maintainAspectRatio: false,
                layout: { padding: { right: 84 } },
                interaction: { mode: 'index', axis: 'y', intersect: false },
                plugins: {
                    legend: { display: false },
                    datalabels: {
                        // one label per row, at the end of the spent stack
                        display: (ctx) => ctx.datasetIndex === (barOver[ctx.dataIndex] > 0 ? 2 : 1) && barSpent[ctx.dataIndex] > 0,
                        anchor: 'end', align: 'end', offset: 4, clamp: true,
                        color: (ctx) => barPct[ctx.dataIndex] === null ? '#006c10' : (barPct[ctx.dataIndex] > 100 ? '#b3261e' : '#191919'),
                        font: { weight: 'bold', size: 11 },
                        formatter: (v, ctx) => barPct[ctx.dataIndex] === null ? 'from Savings' : barPct[ctx.dataIndex] + '%',
                    },
                    tooltip: {
                        // hide empty lines: no "over" part when not over, no "within" part on the Other row
                        filter: (item) => !(item.datasetIndex === 2 && !barOver[item.dataIndex]) && !(item.datasetIndex === 1 && barPct[item.dataIndex] === null),
                        callbacks: {
                            label: (ctx) => {
                                const i = ctx.dataIndex;
                                if (barPct[i] === null) return ctx.datasetIndex === 0 ? ' No budget' : ` Paid from Savings: ${peso.format(ctx.parsed.x)}`;
                                return ` ${ctx.dataset.label}: ${peso.format(ctx.parsed.x)}`;
                            },
                            footer: (items) => {
                                const i = items[0].dataIndex, diff = barBudget[i] - barSpent[i];
                                if (barPct[i] === null) return otherBreakdown;
                                return diff >= 0 ? `${peso.format(diff)} left (${barPct[i]}% used)` : `${peso.format(-diff)} over budget, taken from Savings (${barPct[i]}% used)`;
                            },
                        },
                    },
                },
                scales: {
                    x: { beginAtZero: true, stacked: true, grid: { color: '#e7e7e7' }, border: { color: '#c2c2c2' }, ticks: { callback: (v) => compactPeso.format(v) } },
                    y: { stacked: true, grid: { display: false }, border: { color: '#c2c2c2' }, ticks: { color: '#191919', font: { weight: '600' } } },
                },
            },
        });
        <?php endif; ?>
    </script>
</body>
</html>