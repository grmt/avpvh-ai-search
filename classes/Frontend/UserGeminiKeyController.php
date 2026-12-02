<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * "Your Gemini key" in the workspace toolbar: users save or remove their own
 * key, so their AI answers are billed to them.
 */
class UserGeminiKeyController {
    public const NONCE_ACTION = 'geweb_ai_user_key';
    private const AI_STUDIO_URL = 'https://aistudio.google.com/app/apikey';

    /** @var callable(string):string Returns an error message, or '' when Google accepts the key. */
    private $validate;

    /** @param (callable(string):string)|null $validate */
    public function __construct(?callable $validate = null) {
        $this->validate = $validate ?? [UserGeminiKey::class, 'validate'];
    }

    public function registerHooks(): void {
        GuestAccess::registerFrontendAjax('geweb_save_user_gemini_key', [$this, 'ajaxSave']);
        GuestAccess::registerFrontendAjax('geweb_delete_user_gemini_key', [$this, 'ajaxDelete']);
    }

    public function ajaxSave(): void {
        $userId = $this->authorize();
        $apiKey = UserGeminiKey::normalize(isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : '');
        if ($apiKey === '') {
            wp_send_json_error(['message' => __('This does not look like a Gemini API key.', 'avpvh-ai-search')], 400);
        }
        $error = (string) ($this->validate)($apiKey);
        if ($error !== '') {
            wp_send_json_error(['message' => $error], 400);
        }
        UserGeminiKey::save($userId, $apiKey);
        wp_send_json_success(['hint' => UserGeminiKey::hint($userId)]);
    }

    public function ajaxDelete(): void {
        UserGeminiKey::delete($this->authorize());
        wp_send_json_success(['hint' => '']);
    }

    private function authorize(): int {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
        $userId = get_current_user_id();
        if ($userId <= 0 || !FrontendAiAccess::currentUserCanUseGeminiFrontend()) {
            wp_send_json_error(['message' => FrontendAiAccess::getFrontendDisabledMessage()], 403);
        }
        return $userId;
    }

    /** The toolbar panel; the key itself never leaves the server, only its last four characters. */
    public static function renderPanel(): void {
        $hint = UserGeminiKey::hint(get_current_user_id());
        ?>
        <details class="geweb-ai-user-key" data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php', 'relative')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce(self::NONCE_ACTION)); ?>">
            <summary class="geweb-ai-icon-button geweb-ai-page-toolbar-button geweb-ai-page-toolbar-button--key" title="<?php echo esc_attr__('Your own Gemini API key for AI answers', 'avpvh-ai-search'); ?>">
                <span class="geweb-ai-page-toolbar-button-icon" aria-hidden="true">🔑</span>
                <span class="geweb-ai-page-toolbar-button-label"><?php echo esc_html__('Your Gemini key', 'avpvh-ai-search'); ?></span>
            </summary>
            <div class="geweb-ai-user-key-panel">
                <p class="geweb-ai-user-key-status" aria-live="polite">
                    <?php if ($hint !== ''): ?>
                        <?php /* translators: %s: last four characters of the key */ echo esc_html(sprintf(__('Your key %s is saved. Your AI questions are billed to it.', 'avpvh-ai-search'), $hint)); ?>
                    <?php else: ?>
                        <?php echo esc_html__('No key saved. Searching works without one; to ask the AI, add your own key.', 'avpvh-ai-search'); ?>
                    <?php endif; ?>
                </p>
                <form class="geweb-ai-user-key-form">
                    <label for="geweb-ai-user-key-input"><?php echo esc_html__('Gemini API key', 'avpvh-ai-search'); ?></label>
                    <input type="password" id="geweb-ai-user-key-input" name="api_key" autocomplete="off" spellcheck="false" required>
                    <button type="submit" class="geweb-ai-user-key-save"><?php echo esc_html__('Save', 'avpvh-ai-search'); ?></button>
                    <button type="button" class="geweb-ai-user-key-delete"<?php echo $hint === '' ? ' hidden' : ''; ?>><?php echo esc_html__('Remove key', 'avpvh-ai-search'); ?></button>
                </form>
                <?php UserKeyChoiceView::render(get_current_user_id()); ?>
                <p class="geweb-ai-user-key-help">
                    <?php echo esc_html__('Create a free key in Google AI Studio. Your questions and the matching passages from this site are sent to Google with your key, and any costs are billed to you, not to the site.', 'avpvh-ai-search'); ?>
                    <a href="<?php echo esc_url(self::AI_STUDIO_URL); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__('Google AI Studio', 'avpvh-ai-search'); ?></a>
                </p>
            </div>
        </details>
        <?php
    }
}
