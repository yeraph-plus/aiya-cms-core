<?php

declare(strict_types=1);

namespace Aiya\Core;

use Aiya\Core\Admin\CoverMetabox;
use Aiya\Core\Admin\AdminBarFrontendLink;
use Aiya\Core\Admin\CardThumbnailBulkAction;
use Aiya\Core\Admin\ConvertCodesPage;
use Aiya\Core\Admin\DiscussionModerationPage;
use Aiya\Core\Admin\CreditsPage;
use Aiya\Core\Admin\TagCloudModule;
use Aiya\Core\Admin\EditorPlugins;
use Aiya\Core\Admin\FileServeDialog;
use Aiya\Core\Admin\MetaboxAdmin;
use Aiya\Core\Admin\NotificationPage;
use Aiya\Core\Admin\OperationsPage;
use Aiya\Core\Admin\PaymentsAuditPage;
use Aiya\Core\Admin\PicBedPage;
use Aiya\Core\Admin\PartsDialog;
use Aiya\Core\Admin\PostTypeSwitchBulkAction;
use Aiya\Core\Admin\SettingsAdmin;
use Aiya\Core\Admin\SmiliesDialog;
use Aiya\Core\Admin\TermMoveBulkAction;
use Aiya\Core\Admin\VisibilityMetabox;
use Aiya\Core\Api\Presenter\FilePresenter;
use Aiya\Core\Api\Presenter\PostCardPresenter;
use Aiya\Core\Api\Presenter\RefPresenter;
use Aiya\Core\Api\Presenter\PostPresenter;
use Aiya\Core\Api\Presenter\WireDates;
use Aiya\Core\Api\Rest\RestController;
use Aiya\Core\Api\Rest\TelegramWebhookController;
use Aiya\Core\Contracts\Module;
use Aiya\Core\Domain\Content\ContentQuery;
use Aiya\Core\Domain\Content\SearchDictionary;
use Aiya\Core\Domain\Content\ContentManagementModule;
use Aiya\Core\Domain\Content\ContentEventsModule;
use Aiya\Core\Domain\Content\ContentTypeModule;
use Aiya\Core\Domain\Content\ContentTypeRegistry;
use Aiya\Core\Domain\Content\FrontendModule;
use Aiya\Core\Domain\Mention\Mentions;
use Aiya\Core\Domain\Typography\LightboxModule;
use Aiya\Core\Domain\Typography\TypographyModule;
use Aiya\Core\Domain\Blocks\BlocksModule;
use Aiya\Core\Domain\Content\PostVisibility;
use Aiya\Core\Domain\Content\PostTypeSwitcher;
use Aiya\Core\Domain\Discussion\DiscussionModule;
use Aiya\Core\Domain\Poll\PollModule;
use Aiya\Core\Domain\Poll\PollService;
use Aiya\Core\Domain\Discussion\DiscussionService;
use Aiya\Core\Domain\DevTools\DevToolsModule;
use Aiya\Core\Domain\FileServe\AdapterRegistry;
use Aiya\Core\Domain\FileServe\FileServeModule;
use Aiya\Core\Domain\Content\SlugModule;
use Aiya\Core\Domain\Content\TermExtrasModule;
use Aiya\Core\Domain\Content\TermTaxonomyMover;
use Aiya\Core\Domain\Credit\CreditModule;
use Aiya\Core\Domain\Credit\LedgerService;
use Aiya\Core\Domain\Engagement\CounterService;
use Aiya\Core\Domain\Identity\AvatarModule;
use Aiya\Core\Modules\AvatarAjaxModule;
use Aiya\Core\Modules\TelegramWebhookModule;
use Aiya\Core\Domain\Identity\FavoriteService;
use Aiya\Core\Domain\Identity\IdentityModule;
use Aiya\Core\Domain\Integrations\IntegrationsModule;
use Aiya\Core\Domain\Mail\MailModule;
use Aiya\Core\Domain\Notification\NotificationActions;
use Aiya\Core\Domain\Notification\NotificationModule;
use Aiya\Core\Domain\Operations\OperationsModule;
use Aiya\Core\Domain\Shortcodes\BuiltinShortcodes;
use Aiya\Core\Domain\Shortcodes\ShortcodesModule;
use Aiya\Core\Domain\Shortcodes\ShortcodeRegistry;
use Aiya\Core\Domain\Membership\EntitlementService;
use Aiya\Core\Domain\Membership\MembershipModule;
use Aiya\Core\Domain\Membership\MembershipService;
use Aiya\Core\Domain\Payment\OrderService;
use Aiya\Core\Domain\Payment\PaymentModule;
use Aiya\Core\Domain\Redeem\RedeemCodeService;
use Aiya\Core\Domain\Redeem\RedeemModule;
use Aiya\Core\Domain\Smilies\SmiliesModule;
use Aiya\Core\Domain\Smilies\SmiliesRegistry;
use Aiya\Core\Domain\Smilies\SmiliesRenderer;
use Aiya\Core\Domain\Telegram\Pusher;
use Aiya\Core\Domain\Telegram\TelegramModule;
use Aiya\Core\Domain\ThemeSupport\ThemeSupportModule;
use Aiya\Core\Infrastructure\Headless\HeadlessModule;
use Aiya\Core\Infrastructure\Http\TrustedProxy;
use Aiya\Core\Infrastructure\Security\SecurityModule;
use Aiya\Core\Infrastructure\Uninstall\RemnantCleanupModule;
use Aiya\Core\Infrastructure\Uninstall\UninstallModule;
use Aiya\Core\Infrastructure\Updates\UpdateCheckerModule;
use Aiya\Core\Metadata\Registry as MetadataRegistry;
use Aiya\Core\Modules\MediaModule;
use Aiya\Core\Modules\GofileModule;
use Aiya\Core\Modules\OpenListModule;
use Aiya\Core\Domain\Telegram\FeedIngestor;
use Aiya\Core\Domain\Telegram\TelegramImageStore;
use Aiya\Core\Domain\Telegram\UpdateProcessor;
use Aiya\Core\Runtime\SchemaVersionRunner;
use Aiya\Core\Settings\Registry;

final class Plugin
{
    private static ?self $instance = null;
    private bool $booted = false;
    private Registry $settings;
    private MetadataRegistry $metadata;
    private ContentTypeRegistry $contentTypes;

    /** @var array<class-string<Module>, Module> */
    private array $modules = [];

    /** The Telegram update funnel, built once at the composition root. */
    private UpdateProcessor $telegramIntake;

    /** One-shot rewrite flush marker set by activate() (autoload off). */
    private const FLUSH_REWRITE_FLAG = 'aiya_core_flush_rewrite';

    private function __construct()
    {
        $this->settings = new Registry();
        $this->metadata = new MetadataRegistry();
        $this->contentTypes = new ContentTypeRegistry();
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * Registers modules and hooks. Idempotent, and safe to call on any
     * request; note that on the activation request the settings registry is
     * not populated until init fires.
     */
    public function register(): void
    {
        add_action('init', [$this, 'flushRewritesOnce'], 99);
        $this->addModule(new SettingsAdmin($this->settings));
        $this->addModule(new DevToolsModule($this->settings));
        $this->addModule(new FrontendModule($this->settings));
        $this->addModule(new ContentManagementModule($this->settings));
        $this->addModule(new ContentEventsModule());
        $this->addModule(new HeadlessModule($this->settings));
        $this->addModule(new SecurityModule($this->settings));
        $this->addModule(new TrustedProxy());
        $this->addModule(new RemnantCleanupModule());
        $this->addModule(new UninstallModule($this->settings));
        $this->addModule(new UpdateCheckerModule());
        $avatar = new AvatarModule($this->settings);
        $this->addModule($avatar);
        $this->addModule(new AvatarAjaxModule($avatar));
        // One gate instance for every consumer: the metabox, the REST
        // controllers and the related-post card's summary projection.
        $visibility = new PostVisibility(fn (int $userId): bool => (new MembershipService())->isSponsor($userId));
        $this->addModule(new AdminBarFrontendLink());
        $this->addModule(new SlugModule($this->settings));
        $this->addModule(new ThemeSupportModule());
        $this->addModule(new SmiliesModule());
        $this->addModule(new LightboxModule());
        $this->addModule(new ContentTypeModule($this->contentTypes));
        $this->addModule(new PostTypeSwitchBulkAction(new PostTypeSwitcher()));
        $this->addModule(new TermMoveBulkAction(new TermTaxonomyMover()));
        $this->addModule(new BlocksModule($this->settings));
        $shortcodes = new ShortcodeRegistry();
        $this->addModule(new ShortcodesModule($shortcodes));
        $this->addModule(new PartsDialog($shortcodes));
        $this->addModule(new SmiliesDialog(SmiliesRegistry::shared()));
        $this->addModule(new EditorPlugins());
        $this->addModule(new MetaboxAdmin($this->metadata));
        $this->addModule(new TypographyModule($this->settings, $this->metadata));
        $this->addModule(new TermExtrasModule($this->metadata));

        $this->addModule(new NotificationModule());
        $this->addModule(new NotificationActions());
        $this->addModule(new MailModule());
        $this->addModule(new CreditModule($this->settings));
        $this->addModule(new IntegrationsModule($this->settings));
        $this->addModule(new CreditsPage());
        $this->addModule(new \Aiya\Core\Infrastructure\TransientSweep());
        $this->addModule(new PaymentsAuditPage(new OrderService(), new MembershipService()));
        $this->addModule(new ConvertCodesPage(new RedeemCodeService(new EntitlementService(new LedgerService()))));
        $this->addModule(new OperationsModule());
        $this->addModule(new OperationsPage());
        $this->addModule(new IdentityModule($this->metadata));
        $this->addModule(self::accountDeletionExecutor());
        $this->addModule(new NotificationPage());

        $this->addModule(new MembershipModule($this->settings));
        // The payment and redeem domains register directly after the
        // membership module: their pages ride the same aiya_core_register
        // priority, so the submenu rail's registered order (and with it the
        // rendered order) stays exactly as before the 0.111.0 split.
        $this->addModule(new PaymentModule($this->settings));
        $this->addModule(new RedeemModule());
        $this->addModule(new DiscussionModule());
        $this->addModule(new DiscussionModerationPage());
        $this->addModule(new PollModule());

        $media = new MediaModule($this->settings);
        $this->addModule($media);
        $this->addModule(new CoverMetabox($media->covers(), $media->paths()));
        $this->addModule(new PicBedPage($media->store(), $media->paths()));
        $this->addModule(new CardThumbnailBulkAction(static function (int $postId, bool $force = false) use ($media): void {
            $media->scheduleCardRefresh($postId, $force);
        }));
        $this->addModule(new TagCloudModule());

        // The Telegram update funnel is built once here: the mirror's
        // photo transfers run the media store's pipeline (resize, watermark,
        // format) as every site image, and only the composition root can
        // hand the store into the domain.
        $this->telegramIntake = new UpdateProcessor(
            new FeedIngestor(new TelegramImageStore($media->paths(), $media->store()))
        );
        $this->addModule(new TelegramModule($this->settings));
        $this->addModule(new TelegramWebhookModule());

        // The search dictionary is built once and read lazily: the
        // segmenter only asks for it on the first phrase-carrying search,
        // after every public taxonomy and term is available. Term edits
        // flush the transient through the module's own hooks.
        $searchDictionary = new SearchDictionary();
        $this->addModule($searchDictionary);
        $searchWords = static fn (): array => $searchDictionary->words();

        // The card part reads a post through the Api-layer projection, so
        // the composition root injects that renderer; it needs the media
        // stack above, hence the late registration.
        $contentQuery = new ContentQuery($visibility, $searchWords);
        $postCards = new PostCardPresenter(
            $contentQuery,
            new PostPresenter($media->cards(), new SmiliesRenderer(SmiliesRegistry::shared()), $visibility, new FavoriteService(), new CounterService(), $contentQuery, new Mentions())
        );
        $refPresenter = new RefPresenter(
            static fn (int $postId): string => $postCards->render($postId),
            new DiscussionService()
        );
        $this->addModule(new BuiltinShortcodes(static fn (array $attrs): string => $refPresenter->render($attrs), new PollService(static fn (string $gmt): string => WireDates::fromGmt($gmt))));

        // File downloads: the domain registers the adapters it ships and the
        // settings page they hang off, the OpenList module adds its own
        // section and its two adapters to the same registry, and the metabox
        // is the editor's way into a post's groups.
        $adapters = new AdapterRegistry();
        $fileServe = new FileServeModule($this->settings, $adapters, $visibility);
        $this->addModule($fileServe);
        $this->addModule(new OpenListModule($this->settings, $adapters));
        $this->addModule(new GofileModule($this->settings, $adapters));
        $this->addModule(new FileServeDialog($adapters, $fileServe->files(), new FilePresenter()));

        $this->addModule(new SchemaVersionRunner());
        $this->addModule(new VisibilityMetabox($visibility));
        $this->addModule(new RestController($avatar, $fileServe->files(), $fileServe->downloads(), $media->cards(), $media->store(), $media->paths(), $visibility, $this->telegramIntake, $searchWords));

        // WP 7.1's load_plugin_textdomain no longer falls back to the
        // plugin-local languages dir, so the own .mo is loaded directly
        // and the core call stays as a fallback net for the rest. Registering
        // translations here (before init 0) keeps the aiya_core_register
        // lookups free of just-in-time loading.
        add_action('plugins_loaded', function (): void {
            $mofile = AIYA_CORE_PATH . 'languages/aiya-core-' . determine_locale() . '.mo';
            if (file_exists($mofile)) {
                load_textdomain('aiya-core', $mofile);
            } else {
                load_plugin_textdomain('aiya-core', false, dirname(plugin_basename(AIYA_CORE_FILE)) . '/languages');
            }
        }, 5);

        add_action('init', function (): void {
            do_action('aiya_core_register', $this->settings, $this);
        }, 0);
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;
        $this->register();
    }

    /**
     * Runs on plugin activation. Recording the zero version makes the
     * SchemaVersionRunner execute every registered install migration on the
     * first boot (tables are created only there), while upgrades keep their
     * stored version and skip straight to any pending steps.
     *
     * The headless contract (and every public URL) needs non-plain
     * permalinks — a fresh install defaults to plain, where /wp-json/ only
     * answers through rest_route redirects. A structure is therefore
     * defaulted when empty (never overwritten), and one full rewrite flush
     * is deferred to the next boot, after every post type and taxonomy has
     * registered.
     *
     * The schema version resets to 0.0.0 so a fresh install runs every
     * migration (the 0.43.0 fix). All callbacks are idempotent, so the
     * deactivate/reactivate cycle also replays them harmlessly — but the
     * runner's "keep the stored version" upgrade behaviour only applies
     * to in-place upgrades, not to this activation reset.
     */
    public function activate(): void
    {
        update_option(SchemaVersionRunner::OPTION_NAME, '0.0.0', false);

        if (get_option('permalink_structure') === '') {
            update_option('permalink_structure', '/%postname%/');
        }
        update_option(self::FLUSH_REWRITE_FLAG, 1, false);
    }

    /** Consumes the activation flag: one full rewrite flush on the next boot. */
    public function flushRewritesOnce(): void
    {
        if (!get_option(self::FLUSH_REWRITE_FLAG)) {
            return;
        }
        delete_option(self::FLUSH_REWRITE_FLAG);
        flush_rewrite_rules();
    }

    /**
     * Runs on plugin deactivation. Modules register their cron hooks through
     * the aiya_core_scheduled_events filter so deactivation can clear them;
     * no core events are scheduled today.
     */
    public function deactivate(): void
    {
        foreach ((array) apply_filters('aiya_core_scheduled_events', []) as $hook) {
            wp_clear_scheduled_hook((string) $hook);
        }

        // Args-carrying single events (the per-post card worker) need the
        // args enumeration — a bare clear only matches argless entries, so
        // a pending refresh would survive deactivation and fire once into
        // the void. Same sweep uninstall.php runs. Reference the hook
        // through the owning module's constant so a rename travels.
        foreach (_get_cron_array() as $cronHooks) {
            foreach (($cronHooks[MediaModule::CARD_SINGLE_HOOK] ?? []) as $singleEvent) {
                $singleArgs = array_values((array) ($singleEvent['args'] ?? []));
                wp_clear_scheduled_hook(MediaModule::CARD_SINGLE_HOOK, $singleArgs);
            }
        }
        foreach (_get_cron_array() as $cronHooks) {
            foreach (($cronHooks[Pusher::RETRY_HOOK] ?? []) as $singleEvent) {
                $singleArgs = array_values((array) ($singleEvent['args'] ?? []));
                wp_clear_scheduled_hook(Pusher::RETRY_HOOK, $singleArgs);
            }
        }
        // The per-holder deletion events clear the same way; the usermeta
        // marker survives, and the daily reconcile re-schedules what a
        // reactivation is expected to resume (IdentityModule).
        foreach (_get_cron_array() as $cronHooks) {
            foreach (($cronHooks[IdentityModule::ACCOUNT_DELETE_HOOK] ?? []) as $singleEvent) {
                $singleArgs = array_values((array) ($singleEvent['args'] ?? []));
                wp_clear_scheduled_hook(IdentityModule::ACCOUNT_DELETE_HOOK, $singleArgs);
            }
        }
    }

    /** Complete cleanup inventory, assembled outside Identity. */
    public static function accountDeletionExecutor(): \Aiya\Core\Runtime\AccountDeletionExecutor
    {
        return new \Aiya\Core\Runtime\AccountDeletionExecutor([
            static fn (int $id): bool => (new PollService(static fn (string $gmt): string => WireDates::fromGmt($gmt)))->deleteAccountData($id),
            static fn (int $id): bool => (new DiscussionService())->deleteAccountData($id, \Aiya\Core\Domain\Identity\AccountDeletionService::REASSIGN_USER_ID),
            static fn (int $id): bool => \Aiya\Core\Domain\Content\CommentAnonymizer::forUser($id),
            static fn (int $id): bool => \Aiya\Core\Domain\Identity\AccountDeletionService::deleteAccountData($id),
            static fn (int $id): bool => (new \Aiya\Core\Domain\Notification\NotificationService())->deleteAccountData($id),
            static fn (int $id): bool => (new LedgerService())->deleteAccountData($id),
            static fn (int $id): bool => (new EntitlementService())->deleteAccountData($id),
            static fn (int $id): bool => (new \Aiya\Core\Domain\Operations\StatsRecorder())->deleteAccountData($id),
            static fn (int $id): bool => (new RedeemCodeService(new EntitlementService()))->deleteAccountData($id),
            static fn (int $id): bool => (new \Aiya\Core\Domain\Telegram\ChatStore())->deleteAccountData($id),
            static fn (int $id): bool => (new \Aiya\Core\Domain\Identity\TokenStore())->revokeAll($id),
        ]);
    }

    public function settings(): Registry
    {
        return $this->settings;
    }

    /**
     * The Telegram update funnel built at the composition root: the
     * mirror's photo transfers carry the media pipeline closure, which is
     * only reachable here — the webhook, the CLI poll and the mu-plugin
     * intake all ride this one instance.
     */
    public function telegramIntake(): UpdateProcessor
    {
        return $this->telegramIntake;
    }

    public function metadata(): MetadataRegistry
    {
        return $this->metadata;
    }

    public function contentTypes(): ContentTypeRegistry
    {
        return $this->contentTypes;
    }

    public function addModule(Module $module): void
    {
        $class = $module::class;
        if (isset($this->modules[$class])) {
            return;
        }

        $this->modules[$class] = $module;
        $module->register();
    }
}
