<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * In "Your Gemini key": the one key the user's answers use (their own or a
 * shared one), asking a group for a key, and for group admins the way to
 * the management page.
 */
class UserKeyChoiceView {
    public static function render(int $userId): void {
        $directory = KeyDirectory::current();
        $resolver = new KeyResolver($directory);
        $shared = $resolver->availableSharedKeys($userId);
        $active = $resolver->resolve($userId)['key_id'] ?? '';
        $groups = $resolver->requestNodes($userId);
        $pending = array_filter((new KeyAccessRequests())->ofUser($userId), static fn(array $request): bool => $request['status'] === KeyAccessRequests::PENDING);
        ?>
        <fieldset class="geweb-ai-key-choice">
            <legend><?php echo esc_html__('Key for your AI answers', 'avpvh-ai-search'); ?></legend>
            <span<?php echo UserGeminiKey::has($userId) ? '' : ' hidden'; ?> class="geweb-ai-key-choice-own">
                <input type="radio" id="geweb-ai-key-choice-own" name="geweb_ai_key_choice" value="<?php echo esc_attr(KeyResolver::OWN); ?>"<?php checked($active, KeyResolver::OWN); ?>>
                <label for="geweb-ai-key-choice-own"><?php echo esc_html__('My own key', 'avpvh-ai-search'); ?></label>
            </span>
            <?php foreach ($shared as $keyId => $key): ?>
                <span>
                    <input type="radio" id="<?php echo esc_attr('geweb-ai-key-choice-' . $keyId); ?>" name="geweb_ai_key_choice" value="<?php echo esc_attr($keyId); ?>"<?php checked($active, $keyId); ?>>
                    <label for="<?php echo esc_attr('geweb-ai-key-choice-' . $keyId); ?>"><?php /* translators: 1: key name, 2: group name */ echo esc_html(sprintf(__('%1$s (from %2$s)', 'avpvh-ai-search'), $key['label'], $key['group_label'] ?? $directory->label($key['node']))); ?></label>
                </span>
            <?php endforeach; ?>
            <?php if ($shared === [] && !UserGeminiKey::has($userId)): ?>
                <p><?php echo esc_html__('No key available yet.', 'avpvh-ai-search'); ?></p>
            <?php endif; ?>
        </fieldset>
        <?php if ($groups !== []): ?>
            <form class="geweb-ai-key-request">
                <label for="geweb-ai-key-request-node"><?php echo esc_html__('Ask a group for a shared key', 'avpvh-ai-search'); ?></label>
                <select id="geweb-ai-key-request-node" name="node">
                    <?php foreach ($groups as $node => $groupLabel): ?>
                        <option value="<?php echo esc_attr($node); ?>"><?php echo esc_html($groupLabel); ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="screen-reader-text" for="geweb-ai-key-request-note"><?php echo esc_html__('Note for the group admins', 'avpvh-ai-search'); ?></label>
                <input type="text" id="geweb-ai-key-request-note" name="note" maxlength="500" placeholder="<?php echo esc_attr__('Note for the group admins (optional)', 'avpvh-ai-search'); ?>">
                <button type="submit"><?php echo esc_html__('Request', 'avpvh-ai-search'); ?></button>
                <?php if ($pending !== []): ?>
                    <p class="geweb-ai-key-request-pending"><?php echo esc_html__('Your request is waiting for a group admin.', 'avpvh-ai-search'); ?></p>
                <?php endif; ?>
            </form>
        <?php endif; ?>
        <?php if ($directory->adminNodes($userId) !== []): ?>
            <p><a href="<?php echo esc_url(KeyManagementController::pageUrl()); ?>"><?php echo esc_html__('Manage shared keys and usage', 'avpvh-ai-search'); ?></a></p>
        <?php endif; ?>
        <?php
    }
}
