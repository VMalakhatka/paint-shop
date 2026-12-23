<?php
namespace PaintCore\PCOE;
defined('ABSPATH') || exit;

/** A fatal PHP error cannot go through tick's catch block. Leave only a small, revision-scoped
 * diagnostic for the recovery event. Never serialize the campaign again from shutdown. */
final class BroadcastFailure {
    private static ?array $active = null;
    private static ?string $reserve = null;
    private static bool $registered = false;

    private static function key(int $id): string { return '_pcoe_preparation_failure_'.$id; }

    public static function begin(int $id, int $revision): void {
        if (!self::$registered) {
            // WordPress may call wp_die() before the normal shutdown action (especially in WP-CLI).
            add_filter('wp_php_error_message', static function ($message, $error) {
                self::shutdown($error);
                return $message;
            }, PHP_INT_MIN, 2);
            add_action('shutdown', [self::class,'shutdown'], PHP_INT_MIN, 0);
            register_shutdown_function([self::class,'shutdown']);
            self::$registered = true;
        }
        self::$active = ['id'=>$id, 'revision'=>$revision, 'stage'=>'catalogue'];
        self::$reserve = str_repeat(' ', 1024 * 1024);
    }

    public static function stage(string $stage): void {
        if (self::$active !== null) self::$active['stage'] = $stage;
    }

    public static function end(): void {
        self::$reserve = null;
        self::$active = null;
    }

    public static function shutdown(?array $last = null): void {
        if (self::$active === null) return;
        $failure = self::$active;
        self::end();
        $last ??= error_get_last();
        if (!in_array($last['type'] ?? 0, [E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR], true)) return;
        $message = $last['message'] ?? '';
        if (preg_match('/Allowed memory size of (\d+) bytes exhausted/i', $message, $match)) {
            $failure['memory'] = (int)ceil((int)$match[1]/1048576);
        } elseif (preg_match('/Maximum execution time of (\d+) seconds exceeded/i', $message, $match)) {
            $failure['seconds'] = (int)$match[1];
        }
        update_option(self::key($failure['id']), $failure, false);
    }

    public static function forget(int $id): void {
        delete_option(self::key($id));
    }

    public static function diagnostic(int $id, int $revision): string {
        $failure = get_option(self::key($id), []);
        if (($failure['revision'] ?? null) !== $revision) return '';
        $stage = match ($failure['stage'] ?? '') {
            'photos' => __('Preparing product photos', 'pc-order-import-export'),
            'stock' => __('Capturing stock', 'pc-order-import-export'),
            'excel' => __('Building the Excel file', 'pc-order-import-export'),
            'save' => __('Saving the attachment', 'pc-order-import-export'),
            default => __('Preparing the product list', 'pc-order-import-export'),
        };
        if (isset($failure['memory'])) return sprintf(__('%1$s failed because PHP reached its memory limit of %2$d MB.', 'pc-order-import-export'), $stage, $failure['memory']);
        if (isset($failure['seconds'])) return sprintf(__('%1$s exceeded the PHP time limit of %2$d seconds.', 'pc-order-import-export'), $stage, $failure['seconds']);
        return sprintf(__('%s stopped after a PHP error. Ask the administrator to check the error log.', 'pc-order-import-export'), $stage);
    }
}
