<?php

require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/inc/update.php';
require_auth();

if (!PanelAppUpdate::allowed($pdo, (string) $_SESSION['admin_user'], (string) ($adminnumber ?? ''))) {
    http_response_code(403);
    exit('به‌روزرسانی فقط در دسترس مدیر اصلی است.');
}

header('Cache-Control: no-store');
$updater = new PanelAppUpdate(dirname(__DIR__));
$candidate = $_SESSION['panel_update_candidate'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['_csrf'] ?? null)) {
        http_response_code(403);
        exit;
    }
    csrf_check_post();
    if (function_exists('set_time_limit')) {
        set_time_limit(120);
    }
    unset($_SESSION['panel_update_candidate']);
    try {
        if (($_POST['action'] ?? '') === 'check') {
            $checked = $updater->check();
            if ($checked['base'] === $checked['target']) {
                flash('success', 'آخرین نسخه روی سرور نصب است.');
            } else {
                $_SESSION['panel_update_candidate'] = $checked;
            }
        } elseif (($_POST['action'] ?? '') === 'apply' && is_array($candidate)) {
            $installed = $updater->apply($candidate);
            flash('success', 'نسخهٔ ' . substr($installed, 0, 12) . ' نصب شد.');
        } else {
            flash('error', 'برای نصب، ابتدا نسخهٔ مخزن را بررسی کنید.');
        }
    } catch (PanelUpdateException $e) {
        flash('error', $e->getMessage());
    } catch (Throwable $e) {
        flash('error', 'اجرای به‌روزرسانی روی سرور ناموفق بود.');
    }
    header('Location: update.php', true, 303);
    exit;
}

$installed = null;
$unavailable = null;
try {
    $installed = $updater->installed();
} catch (PanelUpdateException $e) {
    $unavailable = $e->getMessage();
} catch (Throwable $e) {
    $unavailable = 'وضعیت مخزن روی سرور قابل بررسی نیست.';
}

$available = is_array($candidate) && $installed !== null && $installed === ($candidate['base'] ?? null);
$pageTitle = 'به‌روزرسانی میرزابات';
$activeNav = 'settings';
include __DIR__ . '/inc/layout_head.php';
?>

<section class="card fade-up">
    <div class="card-head">
        <div>
            <div class="card-title">به‌روزرسانی میرزابات</div>
            <div class="card-subtitle">بررسی و نصب نسخهٔ منتشرشده در شاخهٔ main مخزن میرزابات</div>
        </div>
        <a href="settings.php?tab=system" class="btn btn-ghost btn-sm">بازگشت به تنظیمات</a>
    </div>
    <div class="card-body" style="display:flex;flex-direction:column;gap:16px">
        <?php if ($unavailable !== null): ?>
            <p role="status"><?= htmlspecialchars($unavailable) ?></p>
        <?php else: ?>
            <div class="kv-list">
                <div class="kv">
                    <span class="kv-key">نسخهٔ نصب‌شده</span>
                    <code class="kv-val" dir="ltr"><?= htmlspecialchars(substr($installed, 0, 12)) ?></code>
                </div>
                <?php if ($available): ?>
                    <div class="kv">
                        <span class="kv-key">نسخهٔ آمادهٔ نصب</span>
                        <code class="kv-val" dir="ltr"><?= htmlspecialchars(substr($candidate['target'], 0, 12)) ?></code>
                    </div>
                <?php endif; ?>
            </div>
            <form method="post" style="display:flex;gap:8px;flex-wrap:wrap">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token()) ?>">
                <button type="submit" name="action" value="check" class="btn <?= $available ? 'btn-ghost' : 'btn-primary' ?>">
                    <?= icon('search', 14) ?> بررسی نسخهٔ جدید
                </button>
                <?php if ($available): ?>
                    <button type="submit" name="action" value="apply" class="btn btn-primary">
                        <?= icon('check', 14) ?> نصب این نسخه
                    </button>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </div>
</section>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
