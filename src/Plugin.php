<?php

namespace b10k\componentguide;

use b10k\componentguide\helpers\ClientReview;
use b10k\componentguide\helpers\OwnPreferences;
use b10k\componentguide\mcp\ContractCheck;
use b10k\componentguide\mcp\McpBrief;
use b10k\componentguide\mcp\McpCompat;
use b10k\componentguide\mcp\Tools;
use b10k\componentguide\models\Settings;
use b10k\componentguide\services\AdapterResolver;
use b10k\componentguide\services\ComponentRepository;
use b10k\componentguide\services\ComponentScanner;
use b10k\componentguide\services\ContractChecker;
use b10k\componentguide\services\ContractInspector;
use b10k\componentguide\services\GalleryMatcher;
use b10k\componentguide\services\PlaceholderResolver;
use b10k\componentguide\services\PreviewRenderer;
use b10k\componentguide\services\StoryParser;
use b10k\componentguide\services\StoryScaffolder;
use b10k\componentguide\services\StoryStatusWriter;
use b10k\componentguide\services\TwigSnippetGenerator;
use b10k\componentguide\services\TwigStoryLoader;
use b10k\componentguide\services\BlockUsage;
use b10k\componentguide\services\SiteExamples;
use b10k\componentguide\services\ClientReviews;
use b10k\componentguide\services\UserStories;
use b10k\componentguide\services\WriteJournal;
use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterUrlRulesEvent;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Console;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\services\UserPermissions;
use craft\utilities\ClearCaches;
use craft\events\RegisterCacheOptionsEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\web\UrlManager;
use craft\web\View;
use yii\base\Event;

/**
 * Component Guide — a Storybook-style browser for reusable Twig components.
 *
 * @property-read ComponentRepository $repository
 * @property-read ComponentScanner $scanner
 * @property-read GalleryMatcher $galleryMatcher
 * @property-read StoryParser $storyParser
 * @property-read StoryScaffolder $storyScaffolder
 * @property-read StoryStatusWriter $storyStatusWriter
 * @property-read WriteJournal $writeJournal
 * @property-read TwigStoryLoader $twigStoryLoader
 * @property-read PreviewRenderer $previewRenderer
 * @property-read PlaceholderResolver $placeholderResolver
 * @property-read TwigSnippetGenerator $snippetGenerator
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const PERMISSION_ACCESS = 'component-guide:access';

    /**
     * Sign off a block — approve the version on screen, or ask for changes.
     * Its own permission, so a client's account can do it and an editor's
     * need not.
     */
    public const PERMISSION_REVIEW = 'component-guide:review';

    /**
     * Clear the client review history — of one block, or of all — in the
     * control panel. Offered only where the Enable History Clearing setting
     * is on; admins have it, like every permission.
     */
    public const PERMISSION_CLEAR_REVIEWS = 'component-guide:clear-reviews';

    /**
     * Editions.
     *
     * The line between them is not "developer features" versus "editor
     * features" — it is *seeing* versus *acting*. Everything that tells you the
     * truth about your own project is free: the component index, previews, the
     * contract badge, loud render errors. What costs money is the plugin doing
     * something on your behalf — writing a filled-in block into an entry, or
     * running unattended in CI.
     *
     * Lite therefore still opens the blocks gallery and still renders every
     * thumbnail. Only the insertion is held back, so an editor sees exactly
     * what the paid edition would give them.
     */
    public const EDITION_LITE = 'lite';
    public const EDITION_PRO = 'pro';

    /** Base path of the story preview route, on the site and in the CP. */
    public const PREVIEW_PATH = 'component-guide/preview';

    public string $schemaVersion = '0.1.0';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    /**
     * Later editions are "greater than" earlier ones, so `is(EDITION_LITE, '>')`
     * means Pro. Order is therefore significant.
     */
    public static function editions(): array
    {
        return [
            self::EDITION_LITE,
            self::EDITION_PRO,
        ];
    }

    /**
     * Whether the paid edition is active.
     *
     * Wrapped rather than calling `is()` at each site so the comparison lives
     * in one place — the same rule as `argFailure()`: an index and a gallery
     * that answer from different functions eventually disagree.
     *
     * Craft only allows edition comparisons once `init()` has run, which is
     * true for every caller here (controllers, event handlers, Twig).
     */
    /**
     * Client review is on: turned on in the settings (off by default — an
     * agency decides to use it with its client) and Pro.
     */
    public function clientReviewEnabled(): bool
    {
        return $this->getSettings()->isOn('enableClientReview') && $this->isPro();
    }

    public function isPro(): bool
    {
        return $this->is(self::EDITION_PRO);
    }

    public static function config(): array
    {
        return [
            'components' => [
                // Wired explicitly (closures, not bare class names) so every
                // constructor dependency is guaranteed to be the plugin's own
                // shared instance. Relying on container autowiring for the
                // nullable TwigStoryLoader parameter could silently resolve to
                // null and disable Twig story support.
                'storyParser' => StoryParser::class,
                'twigStoryLoader' => static fn(): TwigStoryLoader => new TwigStoryLoader(
                    self::getInstance()->getStoryParser(),
                ),
                'scanner' => static fn(): ComponentScanner => new ComponentScanner(
                    self::getInstance()->getStoryParser(),
                    self::getInstance()->getTwigStoryLoader(),
                ),
                'repository' => static fn(): ComponentRepository => new ComponentRepository(
                    self::getInstance()->getScanner(),
                ),
                'galleryMatcher' => GalleryMatcher::class,
                'adapterResolver' => AdapterResolver::class,
                'contractChecker' => ContractChecker::class,
                // Wired explicitly for the same reason as the scanner: the
                // inspector must share the plugin's matcher, or the index
                // and the gallery could answer differently.
                'contractInspector' => static fn(): ContractInspector => new ContractInspector(
                    self::getInstance()->getAdapterResolver(),
                    self::getInstance()->getContractChecker(),
                    self::getInstance()->getGalleryMatcher(),
                ),
                'previewRenderer' => PreviewRenderer::class,
                'placeholderResolver' => PlaceholderResolver::class,
                'userStories' => UserStories::class,
                'clientReviews' => ClientReviews::class,
                'blockUsage' => BlockUsage::class,
                'siteExamples' => SiteExamples::class,
                'snippetGenerator' => TwigSnippetGenerator::class,
                'storyScaffolder' => StoryScaffolder::class,
                'storyStatusWriter' => StoryStatusWriter::class,
                // The journal lives in runtime storage, never in the repo, and
                // looks for `.git/index` above the templates directory so it
                // can drop entries a commit has already taken care of.
                'writeJournal' => static function (): WriteJournal {
                    $path = Craft::$app->getPath();
                    return new WriteJournal(
                        $path->getStoragePath() . '/component-guide/writes.json',
                        WriteJournal::locateGitIndex($path->getSiteTemplatesPath()),
                    );
                },
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        /** @var Settings $settings */
        $settings = $this->getSettings();
        $this->hasCpSection = $settings->enableCpSection;

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->controllerNamespace = 'b10k\\componentguide\\console\\controllers';
        }

        $this->registerPermissions();
        $this->registerCpRoutes();
        $this->registerSiteRoutes();
        $this->registerBlockPicker();
        $this->registerCacheOption();
        $this->registerMcp();
    }

    /**
     * Leaves nothing behind but the files the developer asked for.
     *
     * Craft removes the plugin row, its settings and its permissions itself;
     * the scan cache and our keys in user preferences are ours to drop. Story and marker files stay: they are
     * project code in git, and “remove the plugin and your project is
     * untouched” only holds if we don't delete them.
     */
    public function afterUninstall(): void
    {
        parent::afterUninstall();

        ComponentRepository::invalidateCache();
        $this->removeOwnPreferences();

        $message = 'Component Guide uninstalled. Your story and marker files were left in templates/ — they are plain project files and do nothing without the plugin. See the “Uninstalling” section of the README if you want to remove them too.';

        Craft::info($message, __METHOD__);

        // Console uninstalls are the common case for developers; say it there
        // too, rather than burying the one thing they might wonder about in a
        // log file.
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            Console::output(Console::ansiFormat("\n" . $message . "\n", [Console::FG_GREY]));
        }
    }

    /**
     * Takes our keys out of every user's preferences (see OwnPreferences):
     * editors' variants and clients' reviews go with the plugin, as a plugin's
     * own table would. Never stops the uninstall — at worst the keys stay,
     * unread, as they would have without this.
     */
    private function removeOwnPreferences(): void
    {
        try {
            $db = Craft::$app->getDb();
            $dbType = $db->getSchema()->getTableSchema(Table::USERPREFERENCES)?->columns['preferences']->dbType;
            $query = (new Query())->select(['userId', 'preferences'])->from([Table::USERPREFERENCES]);
            $changes = [];

            // Read first, write after: no update while a batch is open.
            foreach ($query->each(500, $db) as $row) {
                $preferences = is_string($row['preferences']) ? Json::decodeIfJson($row['preferences']) : $row['preferences'];
                if (!is_array($preferences)) {
                    continue;
                }
                [$kept, $changed] = OwnPreferences::strip($preferences);
                if ($changed) {
                    $changes[(int)$row['userId']] = $kept;
                }
            }

            foreach ($changes as $userId => $kept) {
                Db::update(Table::USERPREFERENCES, ['preferences' => Db::prepareValueForDb($kept, $dbType)], ['userId' => $userId], [], false, $db);
            }

            Craft::info(sprintf('Removed Component Guide preferences from %d user(s).', count($changes)), __METHOD__);
        } catch (\Throwable $e) {
            Craft::warning('Could not remove Component Guide user preferences: ' . $e->getMessage(), __METHOD__);
        }
    }

        public function getRepository(): ComponentRepository
    {
        /** @var ComponentRepository $repo */
        $repo = $this->get('repository');
        return $repo;
    }

    public function getScanner(): ComponentScanner
    {
        /** @var ComponentScanner $scanner */
        $scanner = $this->get('scanner');
        return $scanner;
    }

    public function getStoryParser(): StoryParser
    {
        /** @var StoryParser $parser */
        $parser = $this->get('storyParser');
        return $parser;
    }

    public function getTwigStoryLoader(): TwigStoryLoader
    {
        /** @var TwigStoryLoader $loader */
        $loader = $this->get('twigStoryLoader');
        return $loader;
    }

    public function getGalleryMatcher(): GalleryMatcher
    {
        /** @var GalleryMatcher $matcher */
        $matcher = $this->get('galleryMatcher');
        return $matcher;
    }

    public function getAdapterResolver(): AdapterResolver
    {
        /** @var AdapterResolver $resolver */
        $resolver = $this->get('adapterResolver');
        return $resolver;
    }

    public function getContractChecker(): ContractChecker
    {
        /** @var ContractChecker $checker */
        $checker = $this->get('contractChecker');
        return $checker;
    }

    public function getContractInspector(): ContractInspector
    {
        /** @var ContractInspector $inspector */
        $inspector = $this->get('contractInspector');
        return $inspector;
    }

    public function getPreviewRenderer(): PreviewRenderer
    {
        /** @var PreviewRenderer $renderer */
        $renderer = $this->get('previewRenderer');
        return $renderer;
    }

    public function getSnippetGenerator(): TwigSnippetGenerator
    {
        /** @var TwigSnippetGenerator $gen */
        $gen = $this->get('snippetGenerator');
        return $gen;
    }

    public function getStoryScaffolder(): StoryScaffolder
    {
        /** @var StoryScaffolder $scaffolder */
        $scaffolder = $this->get('storyScaffolder');
        return $scaffolder;
    }

    public function getStoryStatusWriter(): StoryStatusWriter
    {
        /** @var StoryStatusWriter $writer */
        $writer = $this->get('storyStatusWriter');
        return $writer;
    }

    public function getWriteJournal(): WriteJournal
    {
        /** @var WriteJournal $journal */
        $journal = $this->get('writeJournal');
        return $journal;
    }

    public function getBlockUsage(): BlockUsage
    {
        /** @var BlockUsage $usage */
        $usage = $this->get('blockUsage');
        return $usage;
    }

    public function getSiteExamples(): SiteExamples
    {
        /** @var SiteExamples $examples */
        $examples = $this->get('siteExamples');
        return $examples;
    }

    public function getClientReviews(): ClientReviews
    {
        /** @var ClientReviews $reviews */
        $reviews = $this->get('clientReviews');
        return $reviews;
    }

    public function getUserStories(): UserStories
    {
        /** @var UserStories $stories */
        $stories = $this->get('userStories');
        return $stories;
    }

    public function getPlaceholderResolver(): PlaceholderResolver
    {
        /** @var PlaceholderResolver $resolver */
        $resolver = $this->get('placeholderResolver');
        return $resolver;
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('component-guide/settings', [
            'plugin' => $this,
            'settings' => $this->getSettings(),
            'overrides' => Craft::$app->getConfig()->getConfigFromFile('component-guide'),
        ]);
    }

    public function getCpNavItem(): ?array
    {
        if (!$this->hasCpSection) {
            return null;
        }

        $item = parent::getCpNavItem();
        $item['label'] = Craft::t('component-guide', 'Component Guide');
        $item['url'] = 'component-guide';
        return $item;
    }

    /**
     * Adds the scan cache to Utilities → Caches, so it can be cleared on its
     * own instead of forcing a global “clear everything”.
     */
    private function registerCacheOption(): void
    {
        Event::on(
            ClearCaches::class,
            ClearCaches::EVENT_REGISTER_CACHE_OPTIONS,
            static function (RegisterCacheOptionsEvent $event): void {
                $event->options[] = [
                    'key' => 'component-guide-scan',
                    'label' => Craft::t('component-guide', 'Component Guide scan cache'),
                    'action' => static fn() => ComponentRepository::invalidateCache(),
                ];
            }
        );
    }

    /**
     * Craft's MCP server (Craft 5.12+): the tools `component-guide.stories`
     * and `component-guide.render`, the contract check in
     * `content-model.audit`, and a word in `info.get` on which blocks are
     * ready for editors. Nothing on an older Craft — the classes are only named, never
     * loaded — and nothing on an ordinary request: both run when an MCP
     * server is built, never on a page.
     *
     * Whatever goes wrong here is logged and left out: Component Guide must
     * not be the reason a site's MCP server stops answering.
     */
    private function registerMcp(): void
    {
        if (!class_exists(\craft\services\Mcp::class)) {
            return;
        }

        // Checks have no event of their own; capability types are collected
        // once per server, before any tool can run — the audit included.
        Event::on(
            \craft\services\Mcp::class,
            \craft\services\Mcp::EVENT_REGISTER_CAPABILITY_TYPES,
            static function ($event): void {
                // Untyped: a handler whose type no longer matches would throw
                // inside Craft, not here.
                if (!$event instanceof \craft\events\RegisterComponentTypesEvent) {
                    return;
                }
                if (McpCompat::toolsFit()) {
                    $event->types[] = Tools::class;
                }
                if (!McpCompat::checkFits()) {
                    return;
                }
                try {
                    $checks = Craft::$app->get('mcp')->getCheckRegistry();
                    if (!in_array(McpBrief::CHECK_ID, $checks->ids(), true)) {
                        $checks->register(ContractCheck::class);
                    }
                } catch (\Throwable $e) {
                    Craft::warning('Component Guide could not add its check to Craft’s MCP server: ' . $e->getMessage(), 'component-guide');
                }
            }
        );

        // The tools ask for control-panel access; the guide's own access is
        // either of two permissions, which an attribute cannot say.
        Event::on(
            \craft\services\Mcp::class,
            \craft\services\Mcp::EVENT_DISCOVERING_CAPABILITY,
            static function ($event): void {
                if (!$event instanceof \craft\mcp\events\DiscoveringCapability) {
                    return;
                }
                try {
                    $handler = $event->reference->handler;
                    if (is_array($handler) && $handler[0] === Tools::class && !self::canAccess()) {
                        $event->allowed = false;
                    }
                } catch (\Throwable $e) {
                    Craft::warning('Component Guide could not check access to its MCP tools: ' . $e->getMessage(), 'component-guide');
                }
            }
        );

        Event::on(
            \craft\mcp\AdminInstructions::class,
            \craft\mcp\AdminInstructions::EVENT_COLLECT_INSTRUCTIONS,
            function ($event): void {
                if (!$event instanceof \craft\mcp\events\CollectingAdminInstructions || !self::canAccess()) {
                    return;
                }
                try {
                    $event->instructions[] = $this->mcpBrief();
                } catch (\Throwable $e) {
                    Craft::warning('Component Guide could not add its MCP instructions: ' . $e->getMessage(), 'component-guide');
                }
            }
        );
    }

    /**
     * The blocks for McpBrief: ready for editors (stable, documented,
     * matched), in the guide's order, with the stories a client approved.
     */
    private function mcpBrief(): string
    {
        $matcher = $this->getGalleryMatcher();
        $review = $this->clientReviewEnabled();
        $states = $review ? $this->getClientReviews()->states() : [];

        $blocks = [];
        $notReady = 0;
        foreach ($this->getRepository()->getAll() as $component) {
            $handle = $matcher->matchedEntryTypeHandle($component);
            if ($handle === null) {
                continue;
            }
            if (!$matcher->isReadyForEditors($component)) {
                $notReady++;
                continue;
            }
            $approved = [];
            foreach ($component->stories as $story) {
                if (($states[$component->id]['stories'][$story->id]['state'] ?? null) === ClientReview::STATE_APPROVED) {
                    $approved[] = $story->title;
                }
            }
            $blocks[] = [
                'title' => $component->title,
                'entryType' => $handle,
                'group' => $component->effectiveGroup(),
                'stories' => array_values(array_map(static fn($story): string => $story->title, $component->stories)),
                'approved' => $approved,
            ];
        }

        return McpBrief::text($blocks, $notReady, $review, McpCompat::toolsFit());
    }

    private function registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function (RegisterUserPermissionsEvent $event): void {
                $review = [
                    self::PERMISSION_REVIEW => [
                        'label' => Craft::t('component-guide', 'Approve blocks or ask for changes (client review)'),
                    ],
                ];
                // Only where clearing is on: a permission for something this
                // environment does not allow would only mislead. The cost:
                // saving a user group where it is off drops the permission
                // from that group (in project config) — documented.
                if ($this->getSettings()->isOn('enableReviewClearing')) {
                    $review[self::PERMISSION_CLEAR_REVIEWS] = [
                        'label' => Craft::t('component-guide', 'Clear the client review history'),
                        'info' => Craft::t('component-guide', 'Deletes decisions by everyone, of one block or of all.'),
                    ];
                }

                // A review is made on the block's page in the Component Guide
                // section, which Craft guards with its own “Access Component
                // Guide” (under General). So the review permission goes under
                // that one: it cannot be ticked without it, and nobody has to
                // read a hint to get it right.
                // Off in the settings (the default), or Lite: no review
                // permission to give, so nobody can be handed a feature the
                // site does not use.
                $withReview = $this->clientReviewEnabled();
                $nested = false;
                foreach ($withReview ? $event->permissions : [] as $i => $group) {
                    if (!isset($group['permissions']) || !is_array($group['permissions'])) {
                        continue;
                    }
                    $nested = self::nestUnder($group['permissions'], 'accessPlugin-component-guide', $review);
                    if ($nested) {
                        $event->permissions[$i] = $group;
                        break;
                    }
                }

                $permissions = [
                    // For editors who use the gallery on their entries but never
                    // open the section; Craft's own permission opens all of it.
                    self::PERMISSION_ACCESS => [
                        'label' => Craft::t('component-guide', 'Use the blocks gallery on page-builder fields'),
                        'info' => Craft::t('component-guide', 'For editors. Not needed by anyone who has “Access Component Guide” under General — that one opens the whole guide.'),
                    ],
                ];
                if ($withReview && !$nested) {
                    // No section (enableCpSection off): nothing to nest under.
                    $permissions += $review;
                }

                $event->permissions[] = [
                    'heading' => Craft::t('component-guide', 'Component Guide'),
                    'permissions' => $permissions,
                ];
            }
        );
    }

    /**
     * Adds $children under the permission named $parent, wherever it sits in
     * a group's tree. Craft nests the plugin-section permissions under
     * “Access the control panel” on Pro, and lists them at the top on Team.
     *
     * @param array<string, mixed> $permissions
     * @param array<string, mixed> $children
     */
    private static function nestUnder(array &$permissions, string $parent, array $children): bool
    {
        foreach ($permissions as $name => &$props) {
            if (!is_array($props)) {
                continue;
            }
            if ($name === $parent) {
                $props['nested'] = array_merge(is_array($props['nested'] ?? null) ? $props['nested'] : [], $children);
                return true;
            }
            if (isset($props['nested']) && is_array($props['nested']) && self::nestUnder($props['nested'], $parent, $children)) {
                return true;
            }
        }
        unset($props);

        return false;
    }

    /**
     * Whether the signed-in user may use the guide — its pages, previews and
     * gallery. Either permission opens it: Craft's own “Access Component
     * Guide” (the control-panel section, under General) or this plugin's
     * gallery permission, for editors who never open the section. One
     * checkbox per person, not two that mean the same.
     */
    public static function canAccess(): bool
    {
        $user = Craft::$app->getUser();

        return $user->checkPermission('accessPlugin-component-guide')
            || $user->checkPermission(self::PERMISSION_ACCESS);
    }

    /**
     * The URL an iframe should load for one story's preview.
     *
     * A site URL, not a control-panel one, and that is the whole point: a CP
     * request is missing every Twig extension that another plugin registers for
     * site requests only — Formie's filters, Sprig, and plenty of project
     * modules. A template that uses one of those does not merely misbehave, it
     * fails to compile, because Twig resolves filters at compile time; even an
     * unreachable branch takes the preview down with an “Unknown filter” parse
     * error. Serving the preview through a site route puts it in the same
     * request shape as the front end, which is what it is supposed to be
     * showing.
     *
     * Headless installs have no site routing at all, so there the CP route
     * stands in.
     */
    /**
     * @param array<string, string> $params Query parameters, e.g. `for=gallery`.
     */
    public static function previewUrl(string $componentId, string $storyId, array $params = []): string
    {
        $path = self::PREVIEW_PATH . "/$componentId/$storyId";

        return Craft::$app->getConfig()->getGeneral()->headlessMode
            ? UrlHelper::cpUrl($path, $params)
            : UrlHelper::siteUrl($path, $params);
    }

    /**
     * An editor's own variant — same site/CP choice as previewUrl().
     */
    /**
     * @param array<string, string> $params Query parameters, e.g. `for=gallery`.
     */
    public static function userStoryPreviewUrl(string $componentId, string $userStoryId, array $params = []): string
    {
        $path = self::PREVIEW_PATH . "/mine/$componentId/$userStoryId";

        return Craft::$app->getConfig()->getGeneral()->headlessMode
            ? UrlHelper::cpUrl($path, $params)
            : UrlHelper::siteUrl($path, $params);
    }

    /**
     * The preview route lives on the site as well, and the site one is what the
     * guide links to (see previewUrl()). The CP rule stays registered so that
     * headless installs and any bookmarked URL keep working.
     */
    private function registerSiteRoutes(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function (RegisterUrlRulesEvent $event): void {
                $event->rules[self::PREVIEW_PATH . '/<componentId:[\w\-]+>/<storyId:[\w\-]+>']
                    = 'component-guide/preview/render';
                $event->rules[self::PREVIEW_PATH . '/mine/<componentId:[\w\-]+>/<userStoryId:[a-f0-9]+>']
                    = 'component-guide/preview/render-mine';
            }
        );
    }

    private function registerCpRoutes(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function (RegisterUrlRulesEvent $event): void {
                $event->rules['component-guide'] = 'component-guide/components/index';
                $event->rules['component-guide/components/<componentId:[\w\-]+>'] = 'component-guide/components/view';
                $event->rules['component-guide/components/<componentId:[\w\-]+>/<storyId:[\w\-]+>'] = 'component-guide/components/view';
                $event->rules[self::PREVIEW_PATH . '/<componentId:[\w\-]+>/<storyId:[\w\-]+>']
                    = 'component-guide/preview/render';
                $event->rules[self::PREVIEW_PATH . '/mine/<componentId:[\w\-]+>/<userStoryId:[a-f0-9]+>']
                    = 'component-guide/preview/render-mine';
                $event->rules['component-guide/picker-map'] = 'component-guide/picker/map';
            }
        );
    }

    /**
     * Loads the Matrix block-picker assets on CP pages for users who can
     * access the guide. The JS enhances Matrix "New Block" menus with a
     * visual gallery of matching components (see web/js/picker.js).
     */
    private function registerBlockPicker(): void
    {
        // Console requests are never CP requests, so one check suffices.
        if (!Craft::$app->getRequest()->getIsCpRequest()) {
            return;
        }

        Event::on(
            View::class,
            View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE,
            function (): void {
                if (!self::canAccess()) {
                    return;
                }

                $view = Craft::$app->getView();
                $view->registerAssetBundle(assetbundles\PickerAsset::class);

                // The gallery opens in both editions; only inserting a block is
                // held back. The flag rides along so the panel can say so in
                // place of the add action, rather than the button vanishing and
                // leaving the editor to wonder what they are missing.
                $view->registerJs(
                    'window.CraftComponentGuide = Object.assign(window.CraftComponentGuide || {}, '
                    . Json::encode([
                        'pro' => $this->isPro(),
                        'zoom' => $this->getSettings()->enablePreviewZoom,
                    ]) . ');',
                    View::POS_HEAD,
                );
            }
        );
    }
}
