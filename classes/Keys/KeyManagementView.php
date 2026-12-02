<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * The page where group admins manage shared Gemini keys: the keys of their
 * groups and who may use them, open requests, and the usage per key.
 */
class KeyManagementView {
    private const USAGE_DAYS = 30;

    private KeyDirectory $directory;
    private SharedKeyStore $store;
    private KeyAccessRequests $requests;
    private string $action = '';

    public function __construct(KeyDirectory $directory, SharedKeyStore $store, KeyAccessRequests $requests) {
        $this->directory = $directory;
        $this->store = $store;
        $this->requests = $requests;
    }

    public function render(int $userId, string $action, string $notice): void {
        $this->action = $action;
        $adminNodes = $this->directory->adminNodes($userId);
        $keys = array_filter($this->store->keys(), static fn(array $key): bool => in_array($key['node'], $adminNodes, true));
        ?>
        <main class="geweb-ai-keys-page">
            <h1><?php echo esc_html__('Shared Gemini keys', 'avpvh-ai-search'); ?></h1>
            <p><?php echo esc_html__('Keys you make available here pay for the AI answers of the groups and members you choose. A key made available to a group also works for every group below it. Members pick one key at a time under "Your Gemini key".', 'avpvh-ai-search'); ?></p>
            <?php if ($notice !== ''): ?>
                <output class="geweb-ai-keys-notice"><?php echo esc_html($notice); ?></output>
            <?php endif; ?>
            <?php $this->renderRequests($adminNodes, $keys); ?>
            <h2><?php echo esc_html__('Keys', 'avpvh-ai-search'); ?></h2>
            <?php if ($keys === []): ?>
                <p><?php echo esc_html__('No shared keys in your groups yet.', 'avpvh-ai-search'); ?></p>
            <?php endif; ?>
            <?php foreach ($keys as $key): ?>
                <?php $this->renderKey($key); ?>
            <?php endforeach; ?>
            <?php $this->renderAddKey($adminNodes); ?>
            <?php $this->renderUsage($keys); ?>
        </main>
        <?php
    }

    /** A form posting one operation; $fields are hidden inputs, $body the visible part. */
    private function form(string $op, array $fields, callable $body): void {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" class="geweb-ai-keys-form">
            <input type="hidden" name="action" value="<?php echo esc_attr($this->action); ?>">
            <input type="hidden" name="op" value="<?php echo esc_attr($op); ?>">
            <?php wp_nonce_field(KeyManagementController::NONCE_ACTION, 'nonce'); ?>
            <?php foreach ($fields as $name => $value): ?>
                <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>">
            <?php endforeach; ?>
            <?php $body(); ?>
        </form>
        <?php
    }

    /**
     * @param array<int,string> $nodes
     */
    private function nodeOptions(array $nodes, string $prefix = ''): void {
        foreach ($nodes as $node) {
            $depth = count($this->directory->lineage($node)) - 1;
            echo '<option value="' . esc_attr($prefix . $node) . '">' . esc_html(str_repeat('— ', max(0, $depth)) . $this->directory->label($node)) . '</option>';
        }
    }

    /**
     * @param array<int,string> $adminNodes
     * @param array<string,array<string,mixed>> $keys
     */
    private function renderRequests(array $adminNodes, array $keys): void {
        $pending = $this->requests->pendingFor($adminNodes);
        if ($pending === []) {
            return;
        }
        ?>
        <h2><?php echo esc_html__('Requests', 'avpvh-ai-search'); ?></h2>
        <?php foreach ($pending as $request): ?>
            <div class="geweb-ai-keys-request">
                <p>
                    <strong><?php echo esc_html($this->requestLabel($request)); ?></strong>
                    — <?php echo esc_html($this->directory->label($request['node'])); ?>
                    <?php if ($request['note'] !== ''): ?><br><em><?php echo esc_html($request['note']); ?></em><?php endif; ?>
                </p>
                <?php
                $usable = array_filter($keys, fn(array $key): bool => $this->directory->isWithin($request['node'], (string) $key['node']));
                $selectId = 'geweb-ai-keys-approve-' . $request['id'];
                $this->form('approve', ['request_id' => $request['id']], function () use ($usable, $selectId): void {
                    ?>
                    <label class="screen-reader-text" for="<?php echo esc_attr($selectId); ?>"><?php echo esc_html__('Key', 'avpvh-ai-search'); ?></label>
                    <select id="<?php echo esc_attr($selectId); ?>" name="key_id" required>
                        <?php foreach ($usable as $key): ?>
                            <option value="<?php echo esc_attr((string) $key['id']); ?>"><?php echo esc_html((string) $key['label']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit"<?php echo $usable === [] ? ' disabled' : ''; ?>><?php echo esc_html__('Approve with this key', 'avpvh-ai-search'); ?></button>
                    <?php
                });
                $this->form('reject', ['request_id' => $request['id']], static function (): void {
                    echo '<button type="submit">' . esc_html__('Reject', 'avpvh-ai-search') . '</button>';
                });
                ?>
            </div>
        <?php endforeach;
    }

    /** @param array{id:string,label:string,node:string,secret:string,created_by:int,created_at:int} $key */
    private function renderKey(array $key): void {
        $below = array_values(array_filter(array_keys($this->directory->nodes()), fn(string $node): bool => $this->directory->isWithin($node, $key['node'])));
        ?>
        <section class="geweb-ai-keys-key">
            <h3><?php echo esc_html($key['label']); ?> <small><?php echo esc_html($this->store->hint($key['id']) . ' · ' . $this->directory->label($key['node'])); ?></small></h3>
            <ul>
                <?php foreach ($this->store->grantsOf($key['id']) as $grant): ?>
                    <li>
                        <?php echo esc_html($this->grantLabel($grant)); ?>
                        <?php $this->form('revoke', ['grant_id' => $grant['id']], static function (): void {
                            echo '<button type="submit">' . esc_html__('Withdraw', 'avpvh-ai-search') . '</button>';
                        }); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php $this->form('grant', ['key_id' => $key['id']], function () use ($below, $key): void {
                ?>
                <label><?php echo esc_html__('Make available to', 'avpvh-ai-search'); ?>
                    <select name="target" required>
                        <optgroup label="<?php echo esc_attr__('Groups (and everything below)', 'avpvh-ai-search'); ?>"><?php $this->nodeOptions($below, 'group:'); ?></optgroup>
                        <optgroup label="<?php echo esc_attr__('Members', 'avpvh-ai-search'); ?>">
                            <?php foreach ($this->directory->memberTargetsWithin($key['node']) as $target => $name): ?>
                                <option value="<?php echo esc_attr($target); ?>"><?php echo esc_html($name); ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    </select>
                </label>
                <button type="submit"><?php echo esc_html__('Make available', 'avpvh-ai-search'); ?></button>
                <?php
            }); ?>
            <?php $this->form('remove_key', ['key_id' => $key['id']], static function (): void {
                echo '<button type="submit" class="geweb-ai-keys-remove">' . esc_html__('Remove key', 'avpvh-ai-search') . '</button>';
            }); ?>
        </section>
        <?php
    }

    private function requestLabel(array $request): string {
        $subject = (string) ($request['subject'] ?? '');
        $user = get_userdata((int) $request['user_id']);
        $identity = $subject !== '' ? $this->directory->ldapSource()?->subjectIdentity($subject) : null;
        $name = $identity['name'] ?? ($user ? $user->display_name : '#' . $request['user_id']);
        return $name . ($subject !== '' ? ' (' . $subject . ')' : '') . (!empty($request['site']) ? ' · ' . $request['site'] : '');
    }

    /** @param array{type:string,target:string} $grant */
    private function grantLabel(array $grant): string {
        if ($grant['type'] === SharedKeyStore::GRANT_SUBJECT) {
            $identity = $this->directory->ldapSource()?->subjectIdentity($grant['target']);
            return $identity !== null ? $identity['name'] . ' (' . $grant['target'] . ')' : $grant['target'];
        }
        if ($grant['type'] === SharedKeyStore::GRANT_USER) {
            $user = get_userdata((int) $grant['target']);
            return $user ? $user->display_name : '#' . $grant['target'];
        }
        /* translators: %s: group name */
        return sprintf(__('Group %s and below', 'avpvh-ai-search'), $this->directory->label($grant['target']));
    }

    /** @param array<int,string> $adminNodes */
    private function renderAddKey(array $adminNodes): void {
        ?>
        <h2><?php echo esc_html__('Add a key', 'avpvh-ai-search'); ?></h2>
        <?php $this->form('add_key', [], function () use ($adminNodes): void {
            ?>
            <label><?php echo esc_html__('Name', 'avpvh-ai-search'); ?> <input type="text" name="label" maxlength="80" required></label>
            <label><?php echo esc_html__('Group', 'avpvh-ai-search'); ?> <select name="node" required><?php $this->nodeOptions($adminNodes); ?></select></label>
            <label><?php echo esc_html__('Gemini API key', 'avpvh-ai-search'); ?> <input type="password" name="api_key" autocomplete="off" required></label>
            <button type="submit"><?php echo esc_html__('Add key', 'avpvh-ai-search'); ?></button>
            <?php
        });
    }

    /** @param array<string,array<string,mixed>> $keys */
    private function renderUsage(array $keys): void {
        $rows = KeyUsageLedger::totals(array_keys($keys), time() - self::USAGE_DAYS * DAY_IN_SECONDS);
        ?>
        <h2><?php /* translators: %d: number of days */ echo esc_html(sprintf(__('Usage in the last %d days', 'avpvh-ai-search'), self::USAGE_DAYS)); ?></h2>
        <?php if ($rows === []): ?>
            <p><?php echo esc_html__('No AI requests with these keys yet.', 'avpvh-ai-search'); ?></p>
        <?php else: ?>
        <table class="geweb-ai-keys-usage">
            <thead><tr>
                <th><?php echo esc_html__('Key', 'avpvh-ai-search'); ?></th><th><?php echo esc_html__('Member', 'avpvh-ai-search'); ?></th>
                <th><?php echo esc_html__('Site', 'avpvh-ai-search'); ?></th>
                <th><?php echo esc_html__('Requests', 'avpvh-ai-search'); ?></th><th><?php echo esc_html__('Input tokens', 'avpvh-ai-search'); ?></th>
                <th><?php echo esc_html__('Output tokens', 'avpvh-ai-search'); ?></th><th><?php echo esc_html__('Estimated cost (USD)', 'avpvh-ai-search'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <?php $user = get_userdata($row['user_id']); ?>
                <tr>
                    <td><?php echo esc_html((string) ($keys[$row['key_id']]['label'] ?? $row['key_id'])); ?></td>
                    <td><?php echo esc_html($user ? $user->display_name : ($row['subject'] ?? '#' . $row['user_id'])); ?></td>
                    <td><?php echo esc_html($row['site'] ?? ''); ?></td>
                    <td><?php echo esc_html(number_format_i18n($row['requests'])); ?></td>
                    <td><?php echo esc_html(number_format_i18n($row['input_tokens'])); ?></td>
                    <td><?php echo esc_html(number_format_i18n($row['output_tokens'])); ?></td>
                    <td><?php echo esc_html(number_format_i18n($row['cost_usd'], 4)); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        <?php
    }
}
