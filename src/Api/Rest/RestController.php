<?php

declare(strict_types=1);

namespace Aiya\Core\Api\Rest;

use Closure;
use Aiya\Core\Api\Presenter\CommentPresenter;
use Aiya\Core\Api\Presenter\FilePresenter;
use Aiya\Core\Api\Presenter\NotificationLinker;
use Aiya\Core\Api\Presenter\NotificationPresenter;
use Aiya\Core\Api\Presenter\PostPresenter;
use Aiya\Core\Api\Presenter\ProfilePresenter;
use Aiya\Core\Api\Presenter\SitePresenter;
use Aiya\Core\Api\Presenter\SmiliesPresenter;
use Aiya\Core\Domain\Telegram\UpdateProcessor;
use Aiya\Core\Api\Presenter\MembershipPresenter;
use Aiya\Core\Api\Presenter\UploadPresenter;
use Aiya\Core\Api\Presenter\UserPresenter;
use Aiya\Core\Api\Presenter\DiscussionPresenter;
use Aiya\Core\Api\Presenter\WireDates;
use Aiya\Core\Contracts\Module;
use Aiya\Core\Domain\Content\ContentQuery;
use Aiya\Core\Domain\Content\CommentQuery;
use Aiya\Core\Domain\Content\PostVisibility;
use Aiya\Core\Domain\Content\HotPostsQuery;
use Aiya\Core\Domain\Mention\Mentions;
use Aiya\Core\Domain\Content\RelatedPostsQuery;
use Aiya\Core\Domain\Credit\LedgerService;
use Aiya\Core\Domain\Discussion\DiscussionLikeService;
use Aiya\Core\Domain\Discussion\DiscussionService;
use Aiya\Core\Domain\Media\CardThumbnailService;
use Aiya\Core\Domain\Media\MediaPaths;
use Aiya\Core\Domain\Media\MediaStore;
use Aiya\Core\Domain\Engagement\CounterService;
use Aiya\Core\Domain\FileServe\DownloadService;
use Aiya\Core\Domain\FileServe\FileService;
use Aiya\Core\Domain\Identity\AvatarModule;
use Aiya\Core\Domain\Identity\FavoriteService;
use Aiya\Core\Domain\Identity\FollowService;
use Aiya\Core\Domain\Identity\PasswordPolicy;
use Aiya\Core\Domain\Identity\PasswordResetService;
use Aiya\Core\Domain\Identity\TokenStore;
use Aiya\Core\Domain\Integrations\TicketService;
use Aiya\Core\Domain\Notification\NotificationService;
use Aiya\Core\Domain\Poll\PollService;
use Aiya\Core\Domain\Smilies\SmiliesRegistry;
use Aiya\Core\Domain\Telegram\ChatStore;
use Aiya\Core\Domain\Telegram\FeedIngestor;
use Aiya\Core\Domain\Telegram\Relay;
use Aiya\Core\Domain\Smilies\SmiliesRenderer;
use Aiya\Core\Domain\Membership\EntitlementService;
use Aiya\Core\Domain\Membership\MembershipService;
use Aiya\Core\Domain\Payment\OrderService;
use Aiya\Core\Domain\Redeem\RedeemCodeService;
use Aiya\Infra\OpenCc\Converter;

/**
 * Module owning the versioned headless API (`aiya/core/v1`): bearer-token
 * authentication, the auth and self-service user controllers, engagement
 * counters, and the public content read routes (site shell, primary
 * menu, terms, posts).
 */
final class RestController implements Module
{
    /** @var (Closure(): list<string>)|null */
    private ?Closure $searchWords;

    /**
     * @param (Closure(): list<string>)|null $searchWords Lazy site
     *        dictionary shared by both content read paths (the search
     *        controller and the presenter's content query).
     */
    public function __construct(
        private AvatarModule $avatars,
        private FileService $files,
        private DownloadService $downloads,
        private CardThumbnailService $cards,
        private MediaStore $store,
        private MediaPaths $paths,
        private PostVisibility $visibility,
        private UpdateProcessor $telegramIntake,
        ?Closure $searchWords = null,
    ) {
        $this->searchWords = $searchWords;
    }

    public function register(): void
    {
        Envelope::register();
        BanGate::register();
        (new ScriptVariant(new Converter()))->register();
        (new CorsHeaders(fn (): array => array_values(array_map('strval', (array) aiya_core_opt('optimization', 'rest_allowed_origins', [])))))->register();
        (new HttpCache())->register();

        $tokens = new TokenStore();
        $authentication = new TokenAuthentication($tokens);
        $authentication->register();

        $smilies = SmiliesRegistry::shared();
        $smiliesRenderer = new SmiliesRenderer($smilies);

        add_action('rest_api_init', function () use ($tokens, $authentication, $smiliesRenderer, $smilies): void {
            $presenter = new UserPresenter();
            $policy = new PasswordPolicy();
            $favorites = new FavoriteService();
            $mentions = new Mentions();
            $contentQuery = new ContentQuery($this->visibility, $this->searchWords);
            $postPresenter = new PostPresenter($this->cards, $smiliesRenderer, $this->visibility, $favorites, new CounterService(), $contentQuery, $mentions);

            (new AuthController(
                $tokens,
                new PasswordResetService(),
                $authentication,
                $policy,
                new RateLimiter(),
                $presenter,
                new \Aiya\Core\Domain\Identity\AccountService($tokens, $policy)
            ))->registerRoutes();

            (new UserController($presenter, $this->avatars, new \Aiya\Core\Domain\Identity\AccountService($tokens, $policy), $postPresenter, $favorites, new FollowService(), new RateLimiter()))->registerRoutes();

            (new CounterController(new CounterService(), new RateLimiter()))->registerRoutes();

            (new CommentsController(new RateLimiter(), new CommentQuery($this->visibility), new CommentPresenter($smiliesRenderer, $mentions)))->registerRoutes();

            (new UploadsController($this->store, $this->paths, new RateLimiter(), new UploadPresenter()))->registerRoutes();

            (new ContentController(
                new ContentQuery($this->visibility, $this->searchWords),
                new RelatedPostsQuery($this->visibility),
                new HotPostsQuery($this->visibility),
                $postPresenter,
                new SitePresenter(),
                new ProfilePresenter($postPresenter, $favorites, $presenter, new FollowService()),
                new RateLimiter()
            ))->registerRoutes();

            // The channel mirror's public feed (the Telegram domain's one
            // contract surface).
            (new ChannelController(new FeedIngestor()))->registerRoutes();

            // The support chat's visitor surface (login-only reads and
            // metered sends; the Telegram side rides the webhook).
            (new ChatController(new ChatStore(), new Relay(), new RateLimiter()))->registerRoutes();

            // The Telegram webhook intake (platform pushes, outside the
            // contract namespace).
            (new TelegramWebhookController($this->telegramIntake))->registerRoutes();

            (new SmiliesController($smilies, new SmiliesPresenter()))->registerRoutes();

            (new NotificationController(new NotificationService(), $presenter, new NotificationPresenter(new NotificationLinker())))->registerRoutes();

            $ledger = new LedgerService();
            $entitlements = new EntitlementService($ledger);
            (new CreditController($ledger, new RedeemCodeService($entitlements), new RateLimiter()))->registerRoutes();

            // Companion-service machine endpoints (GatewayController-style:
            // outside the contract namespace, bare JSON, route-level auth).
            (new IntegrationsController(new TicketService(), $ledger, new RateLimiter(), $authentication))->registerRoutes();

            // The membership domain is live again since the 0.50.0 tier
            // rewrite; Admin surfaces live under the membership menu.
            $membership = new MembershipService();
            $entitlements = new EntitlementService($ledger);
            (new MembershipController($membership, $entitlements, $ledger, new OrderService(), new RateLimiter(), new MembershipPresenter()))->registerRoutes();

            (new GatewayController(new OrderService(), $entitlements))->registerRoutes();

            $discussionLikes = new DiscussionLikeService();
            $threads = new DiscussionService($discussionLikes);
            (new DiscussionController($threads, new DiscussionPresenter($smiliesRenderer, $threads, $discussionLikes, $mentions), $discussionLikes, new RateLimiter()))->registerRoutes();
            (new PollController(new PollService(static fn (string $gmt): string => WireDates::fromGmt($gmt)), new RateLimiter()))->registerRoutes();

            (new FileServeController($this->files, $this->downloads, new FilePresenter(), new RateLimiter()))->registerRoutes();
        });
    }
}
