<?php

namespace b10k\componentguide\controllers;

use b10k\componentguide\helpers\ClientReview;
use b10k\componentguide\helpers\StoryControls;
use b10k\componentguide\helpers\UserStoryBuilder;
use b10k\componentguide\models\AdapterBinding;
use b10k\componentguide\models\ComponentDefinition;
use b10k\componentguide\models\StoryDefinition;
use b10k\componentguide\Plugin;
use b10k\componentguide\services\SiteExamples;
use Craft;
use InvalidArgumentException;
use craft\web\Controller;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Renders the component index and detail pages in the control panel.
 *
 * Thin: it validates the request, reads normalized data from the repository, and
 * renders CP templates. All discovery/rendering logic lives in services.
 */
class ComponentsController extends Controller
{
    protected array|bool|int $allowAnonymous = false;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requireCpRequest();
        if (!Plugin::canAccess()) {
            throw new \yii\web\ForbiddenHttpException('User is not permitted to perform this action.');
        }
        return true;
    }

    public function actionIndex(): Response
    {
        $repository = Plugin::getInstance()->getRepository();
        $matcher = Plugin::getInstance()->getGalleryMatcher();
        $components = $repository->getAll();

        // One preview URL per documented component, built in the one place that
        // decides site-vs-CP, so the cards and the picker cannot drift apart.
        $previewUrls = [];
        // And one per story, for “Variants as cards”.
        $storyPreviewUrls = [];
        // Versioned, so the browser keeps thumbnails until something they are
        // made from changes (PreviewRenderer::version()).
        $version = ['v' => Plugin::getInstance()->getPreviewRenderer()->version()];
        // A block without a story, but on a page: its preview comes from there
        // (SiteExamples). Decided from the usage map, which the sidebar filter
        // reads anyway — no query per card. The rare block that is only on a
        // page this person may not open renders a short note instead.
        $usage = Plugin::getInstance()->getBlockUsage()->usage();
        $sitePreviewUrls = [];
        foreach ($components as $component) {
            $firstStory = $component->stories[0] ?? null;
            if ($firstStory !== null) {
                $previewUrls[$component->id] = Plugin::previewUrl($component->id, $firstStory->id, $version);
            } elseif (!$component->isDocumented && ($usage[$component->id] ?? null) === 'used') {
                $sitePreviewUrls[$component->id] = Plugin::previewUrl($component->id, SiteExamples::STORY_ID, $version);
            }
            foreach ($component->stories as $story) {
                $storyPreviewUrls[$component->id][$story->id] = Plugin::previewUrl($component->id, $story->id, $version);
            }
        }

        // Three files can each be correct on their own and still combine into
        // a card no editor can reproduce — the story shows it, the adapter
        // passes it through, the entry type has no field for it. Computed here
        // rather than during the scan because it depends on entry types, which
        // change without any template changing.
        $contractErrors = Plugin::getInstance()->getContractInspector()->inspect(
            $components,
            \Craft::$app->getPath()->getSiteTemplatesPath(),
        );

        return $this->renderTemplate('component-guide/components/index', [
            'title' => \Craft::t('component-guide', 'Component Guide'),
            'grouped' => $repository->getGrouped(),
            ...$this->reviewVars(),
            'componentCount' => $repository->componentCount(),
            'storyCount' => $repository->storyCount(),
            'scanErrors' => $repository->getErrors(),
            'groupMeta' => $repository->getGroupMeta(),
            'undocumentedCount' => $repository->undocumentedCount(),
            // Kept in sync with the scanner so onboarding copy can't drift.
            'markerFiles' => \b10k\componentguide\services\ComponentScanner::MARKER_FILES,
            'canScaffold' => $this->canScaffold(),
            'scaffoldBlockedReason' => $this->scaffoldBlockedReason(),
            'statesByComponent' => $this->detectStates($components),
            // What the editor half of the plugin actually amounts to on THIS
            // project, as a number rather than a claim. `entryTypeNames` is
            // every component the gallery knows about (disabled and story-less
            // included); `galleryReadyCount` is the subset an editor can add
            // and see — the completed handoffs.
            'entryTypeNames' => $matcher->entryTypeNames($components),
            'galleryReadyCount' => $matcher->countReadyForEditors($components),
            'galleryMatchedCount' => $matcher->countMatched($components),
            // What the sentence under the counts is allowed to promise: in Lite
            // the gallery opens but the click does not insert, so “add with a
            // click” would be a lie there.
            'pro' => Plugin::getInstance()->isPro(),
            // Files the CP itself changed and that are still, verifiably, in
            // that changed state — see WriteJournal. Relative paths only: the
            // CP never echoes absolute paths.
            'previewUrls' => $previewUrls,
            'storyPreviewUrls' => $storyPreviewUrls,
            'sitePreviewUrls' => $sitePreviewUrls,
            'foundOnSite' => $this->foundOnSite($components),
            // Used on a page or not, for the sidebar filter (matched blocks only).
            'usage' => $usage,
            'contractErrors' => $contractErrors,
            'cpWrites' => \Craft::$app->getUser()->getIsAdmin() ? $this->cpWrites() : [],
            // The status toggle writes into templates/ exactly like the
            // scaffolder, so it opens and closes with the same two gates.
            'canToggleStatus' => $this->canScaffold(),
            'settings' => Plugin::getInstance()->getSettings(),
        ]);
    }

    public function actionView(string $componentId, ?string $storyId = null): Response
    {
        $plugin = Plugin::getInstance();
        $component = $plugin->getRepository()->getById($componentId);

        if ($component === null) {
            throw new NotFoundHttpException('Component not found.');
        }

        $story = $storyId !== null
            ? $component->getStory($storyId)
            : ($component->stories[0] ?? null);

        if ($storyId !== null && $story === null) {
            throw new NotFoundHttpException('Story not found.');
        }

        // No story yet: show the block as it is on a page (SiteExamples) —
        // a preview only, without Controls, review or a snippet to copy.
        $siteExample = null;
        if ($story === null && $storyId === null) {
            $story = $plugin->getSiteExamples()->story($component);
            $siteExample = $story !== null ? $plugin->getSiteExamples()->example($component) : null;
        }
        $fromSite = $siteExample !== null;

        // A template that reads the block itself is included with the block,
        // not with the story's values — those are the block's field contents,
        // and pasting them as include arguments would do nothing.
        $binding = $plugin->getContractInspector()->bindings(
            [$component],
            Craft::$app->getPath()->getSiteTemplatesPath(),
        )[$component->id] ?? null;
        $self = $binding !== null && $binding->selfReading ? $binding : null;
        $snippet = match (true) {
            $story === null, $fromSite => null,
            $self !== null => sprintf(
                "{%% include '%s' with { %s: %s } only %%}",
                $component->templatePath,
                $self->blockRoot,
                $self->blockRoot,
            ),
            default => $plugin->getSnippetGenerator()->generate($component->templatePath, $story->args),
        };

        $matcher = $plugin->getGalleryMatcher();

        return $this->renderTemplate('component-guide/components/view', [
            'title' => $component->title,
            'component' => $component,
            'grouped' => $plugin->getRepository()->getGrouped(),
            'controls' => $story !== null && !$fromSite ? $this->controls($component, $story, $binding) : [],
            // Client review, made on this page: where each story stands, read
            // for everyone with access — the developer is who has to see it.
            ...$this->reviewVars($component->id, $fromSite ? null : $story),
            // The page the shown block is on, for the note under the preview.
            'siteExample' => $siteExample === null ? null : [
                'title' => trim($siteExample['root']->getUiLabel()) ?: (string)$siteExample['root'],
                'url' => $siteExample['root']->getCpEditUrl(),
            ],
            'canScaffold' => $this->canScaffold(),
            // The card's ≠ badge has to be on the page and in the sidebar
            // too: someone moving between blocks there never sees the cards.
            'contractErrors' => $plugin->getContractInspector()->inspect(
                $plugin->getRepository()->getAll(),
                Craft::$app->getPath()->getSiteTemplatesPath(),
            ),
            'pro' => $plugin->isPro(),
            'entryTypeName' => $matcher->matchedEntryType($component),
            'readyForEditors' => $matcher->isReadyForEditors($component),
            'story' => $story,
            // Where the block is: pages, and any other element an editor
            // opens. Null for a component no entry type matches.
            'usedOn' => $plugin->getBlockUsage()->of($component),
            'usage' => $plugin->getBlockUsage()->usage(),
            'previewUrl' => $story !== null
                ? Plugin::previewUrl($component->id, $story->id)
                : null,
            'snippet' => $snippet,
            // Same gate as the index toggle; the detail page is where a
            // reviewer actually looks at the preview before promoting.
            'canToggleStatus' => $this->canScaffold(),
            'enableIframePreview' => $plugin->getSettings()->enableIframePreview,
        ]);
    }

    /**
     * Where the blocks found by name live, for the banner over the cards: how
     * many, and the folder most of them are in.
     *
     * `unmarked` is the folder again when no marker file covers it — for the
     * tip that suggests one — and null when one does.
     *
     * @param ComponentDefinition[] $components
     * @return array{count: int, folder: string|null, unmarked: string|null}
     */
    private function foundOnSite(array $components): array
    {
        $folders = [];
        $unmarked = [];
        $templates = $this->templatesFolder();
        foreach ($components as $component) {
            if ($component->foundOnSite) {
                $folder = rtrim($templates . '/' . ltrim(dirname($component->templatePath), './'), '/');
                $folders[$folder] = ($folders[$folder] ?? 0) + 1;
                // The scanner leaves the group empty outside a marker.
                if ($component->group === null) {
                    $unmarked[$folder] = true;
                }
            }
        }
        arsort($folders);
        $folder = array_key_first($folders);

        return [
            'count' => array_sum($folders),
            'folder' => $folder,
            'unmarked' => $folder !== null && isset($unmarked[$folder]) ? $folder : null,
        ];
    }

    /**
     * The site's templates folder as the project names it: relative to the
     * project root, the way a command run there needs it — `templates` on
     * almost every site, whatever CRAFT_TEMPLATES_PATH says on the rest. Never
     * an absolute path: the control panel does not show the server's layout.
     */
    private function templatesFolder(): string
    {
        $templates = str_replace('\\', '/', (string)realpath(Craft::$app->getPath()->getSiteTemplatesPath()));
        $root = str_replace('\\', '/', (string)realpath((string)Craft::getAlias('@root')));
        if ($templates !== '' && $root !== '' && str_starts_with($templates, $root . '/')) {
            return substr($templates, strlen($root) + 1);
        }

        return 'templates';
    }

    /**
     * The story as changed on the component page, as Twig a developer pastes
     * into the story file — the same writer as an editor's shared variant, so
     * the two can never disagree about quoting.
     */
    public function actionStorySnippet(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $component = Plugin::getInstance()->getRepository()->getById(
            (string)$this->request->getRequiredBodyParam('componentId'),
        );
        $story = $component?->getStory((string)$this->request->getRequiredBodyParam('storyId'));
        if ($component === null || $story === null) {
            throw new NotFoundHttpException('Story not found.');
        }

        try {
            $overrides = StoryControls::decodeOverrides((string)$this->request->getBodyParam('args', ''));
        } catch (InvalidArgumentException $e) {
            throw new BadRequestHttpException($e->getMessage(), 0, $e);
        }

        $edited = StoryControls::withOverrides($story, $overrides);

        return $this->asJson([
            'snippet' => UserStoryBuilder::snippet(
                UserStoryBuilder::attributedTitle(
                    $story->title,
                    Craft::$app->getUser()->getIdentity()?->getName(),
                    new \DateTimeImmutable(),
                ),
                $edited->args,
                UserStoryBuilder::supportsInlineComments()
                    ? $component->title . ' · ' . $component->storyFilePath
                    : null,
            ),
            'file' => $component->storyFilePath,
        ]);
    }

    /**
     * One control per argument of the story, typed from the best source there
     * is: the block's own fields, then the literals the template compares an
     * argument with, then the values the stories give it.
     *
     * @return list<array<string, mixed>>
     */
    private function controls(ComponentDefinition $component, StoryDefinition $story, ?AdapterBinding $binding): array
    {
        $plugin = Plugin::getInstance();

        $enums = [];
        if (is_readable($component->absoluteTemplatePath)) {
            $source = @file_get_contents($component->absoluteTemplatePath);
            if ($source !== false) {
                $enums = $plugin->getStoryScaffolder()->detectEnums($source);
            }
        }

        $fields = [];
        $handle = $binding !== null ? $plugin->getGalleryMatcher()->matchedEntryTypeHandle($component) : null;
        $schema = $handle !== null ? $plugin->getContractInspector()->entryTypeSchema($handle) : null;
        $schemaFields = is_array($schema['fields'] ?? null) ? $schema['fields'] : [];

        if ($binding !== null && $binding->selfReading) {
            // The arguments are the block's fields.
            $fields = $schemaFields;
        } elseif ($binding !== null) {
            // An adapter feeds each argument from a field; the field says
            // what kind of value it is, and which options it allows.
            foreach (array_keys($binding->args) as $arg) {
                $field = $binding->fieldFor((string)$arg);
                if ($field !== null && isset($schemaFields[$field])) {
                    $fields[(string)$arg] = $schemaFields[$field];
                }
            }
        }

        return StoryControls::build(
            $story,
            $component->stories,
            $enums,
            $fields,
            $binding !== null && $binding->selfReading,
        );
    }

    /**
     * How many built-in states the scaffolder can find per undocumented
     * component, so the index can offer “one story per state” only where that
     * would actually produce more than one story.
     *
     * Costs one small file read per undocumented component, and only where
     * scaffolding is available at all.
     *
     * @param \b10k\componentguide\models\ComponentDefinition[] $components
     * @return array<string, array{var: string, values: string[]}>
     */
    private function detectStates(array $components): array
    {
        if (!$this->canScaffold()) {
            return [];
        }

        $scaffolder = Plugin::getInstance()->getStoryScaffolder();
        $states = [];

        foreach ($components as $component) {
            if ($component->isDocumented || !is_readable($component->absoluteTemplatePath)) {
                continue;
            }
            $source = @file_get_contents($component->absoluteTemplatePath);
            if ($source === false) {
                continue;
            }
            $detected = $scaffolder->detectStates($source);
            if ($detected !== null) {
                $states[$component->id] = $detected;
            }
        }

        return $states;
    }

    /**
     * Whether story files may be written from the control panel.
     *
     * Two independent gates, and the index needs to know which one closed —
     * an absent button with no reason is a mystery, and the two reasons call
     * for different actions.
     *
     * @return null|'not-admin'|'admin-changes'|'read-only' Null when scaffolding is available.
     */
    /**
     * What the templates need about client review. With it off (the default)
     * or in Lite: nothing — no states, no counts, no export.
     *
     * @return array<string, mixed>
     */
    private function reviewVars(?string $componentId = null, ?StoryDefinition $story = null): array
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->clientReviewEnabled()) {
            return ['reviewEnabled' => false, 'reviewStates' => [], 'reviewHistory' => [], 'canReview' => false, 'reviewsNew' => 0, 'reviewsExportedOn' => null, 'reviewsTotal' => 0, 'reviewsOnBlock' => 0, 'canClearReviews' => false];
        }

        $reviews = $plugin->getClientReviews();

        return [
            'reviewEnabled' => true,
            'reviewStates' => $reviews->states(),
            // Each decision says whether it carries values other than the
            // story's own — what the reviewer tried in Controls.
            'reviewHistory' => $componentId !== null && $story !== null
                ? array_map(
                    static fn(array $r): array => $r + ['tried' => !ClientReview::sameArgs($r['args'], $story->args)],
                    $reviews->history($componentId, $story->id),
                )
                : [],
            'canReview' => $reviews->canReview(),
            'reviewsNew' => $reviews->newSinceExport(),
            'reviewsExportedOn' => $reviews->exportedOn(),
            // “Clear history”, where the settings allow it, for whoever has
            // the permission (admins do): how much there is to clear.
            'canClearReviews' => $plugin->getSettings()->isOn('enableReviewClearing')
                && Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_CLEAR_REVIEWS),
            'reviewsTotal' => count($reviews->all()),
            'reviewsOnBlock' => $componentId !== null
                ? count(array_filter($reviews->all(), static fn(array $r): bool => $r['componentId'] === $componentId))
                : 0,
        ];
    }

    private function scaffoldBlockedReason(): ?string
    {
        // Writing project files is a developer's act. A client reviewing
        // blocks, or an editor, sees the guide — not buttons that change git.
        if (!\Craft::$app->getUser()->getIsAdmin()) {
            return 'not-admin';
        }

        // Craft's own signal for “this environment may change project files”:
        // true on local and staging by convention, false on production.
        if (!\Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            return 'admin-changes';
        }

        // Verified on Craft Cloud, 24.08.2026: with allowAdminChanges on, the
        // button appeared and the write failed, because the deployed
        // filesystem is read-only. Offering an action the environment cannot
        // perform is worse than not offering it.
        if (!is_writable(\Craft::$app->getPath()->getSiteTemplatesPath())) {
            return 'read-only';
        }

        return null;
    }

    private function canScaffold(): bool
    {
        return $this->scaffoldBlockedReason() === null;
    }

    /**
     * Generates a story scaffold for an undocumented component and redirects
     * to its (now documented) detail page.
     *
     * Writes into the project's templates directory, so it follows Craft's
     * `allowAdminChanges` — see {@see canScaffold()}. The index renders an
     * explanatory notice instead of the button where that is off.
     */
    public function actionScaffold(): Response
    {
        $this->requirePostRequest();

        if (!$this->canScaffold()) {
            throw new ForbiddenHttpException(match ($this->scaffoldBlockedReason()) {
                'not-admin' => 'Only an admin can write story files.',
                'read-only' => 'The templates directory is read-only on this environment, so story files cannot be created here.',
                default => 'Story scaffolding is disabled in this environment (allowAdminChanges).',
            });
        }

        $componentId = (string)$this->request->getRequiredBodyParam('componentId');
        $plugin = Plugin::getInstance();
        $component = $plugin->getRepository()->getById($componentId);

        if ($component === null) {
            throw new NotFoundHttpException('Component not found.');
        }

        try {
            // Twig is the scaffold default: same language as the component.
            $storyPath = $plugin->getStoryScaffolder()->scaffold(
                $component,
                $plugin->getSettings()->twigStorySuffix(),
                (bool)$this->request->getBodyParam('states'),
            );
            $hash = @sha1_file($storyPath);
            if ($hash !== false) {
                $plugin->getWriteJournal()->record($storyPath, $hash, 'scaffold');
            }
        } catch (\RuntimeException $e) {
            $this->setFailFlash($e->getMessage());
            return $this->redirect('component-guide');
        }

        $this->setSuccessFlash(\Craft::t(
            'component-guide',
            'Story scaffold created — the args are guesses, review them until the preview looks right.',
        ));

        // The new story file changes the scan fingerprint, so the fresh scan
        // already sees this component as documented.
        return $this->redirect('component-guide/components/' . $component->id);
    }

    /**
     * Flips a documented component between `draft` and `stable` — the one
     * status change that is a review decision rather than a design one.
     *
     * `beta` and `deprecated` are left to the IDE on purpose: both express
     * developer intent about a component's lifecycle, not a verdict on a
     * generated story. The toggle exists because an agent or the scaffolder
     * can leave forty drafts behind, and promoting each one by opening a file
     * is the kind of chore that makes “help” feel like more work.
     *
     * Writes into templates/, so it shares the scaffolder's gates, and every
     * write is journalled so the index can report it — the CP has no
     * `git status`, so it has to say what it did itself.
     */
    public function actionSetStatus(): Response
    {
        $this->requirePostRequest();

        if (!$this->canScaffold()) {
            throw new ForbiddenHttpException(match ($this->scaffoldBlockedReason()) {
                'not-admin' => 'Only an admin can write story files.',
                'read-only' => 'The templates directory is read-only on this environment, so story files cannot be changed here.',
                default => 'Changing story files is disabled in this environment (allowAdminChanges).',
            });
        }

        $componentId = (string)$this->request->getRequiredBodyParam('componentId');
        $status = (string)$this->request->getRequiredBodyParam('status');

        if (!in_array($status, ['draft', 'stable'], true)) {
            throw new BadRequestHttpException('Only draft and stable can be set from the control panel.');
        }

        $plugin = Plugin::getInstance();
        $component = $plugin->getRepository()->getById($componentId);

        if ($component === null || !$component->isDocumented) {
            throw new NotFoundHttpException('Component not found.');
        }

        // A story without a status, or with beta/deprecated, was written that
        // way by hand. The toggle is for reviewing drafts, not for overriding
        // decisions.
        if (!in_array($component->status, ['draft', 'stable'], true)) {
            throw new BadRequestHttpException('This component’s status is set in its story file and is not a draft/stable toggle.');
        }

        $storyPath = $this->storyAbsolutePath($component->storyFilePath);

        try {
            $hash = $plugin->getStoryStatusWriter()->setStatus($storyPath, $status);
            $plugin->getWriteJournal()->record($storyPath, $hash, 'status');
        } catch (\RuntimeException $e) {
            return $this->asFailure($e->getMessage());
        }

        $message = $status === 'stable'
            ? \Craft::t('component-guide', '“{title}” is stable — editors can now add it from the blocks gallery.', ['title' => $component->title])
            : \Craft::t('component-guide', '“{title}” is back to draft.', ['title' => $component->title]);

        // The file's mtime changed, so the scan fingerprint changed and the
        // next read is a fresh scan. The reviewer is halfway down a list of
        // forty cards, though, so nothing reloads: the response carries every
        // piece of state the page shows about this component, and the JS
        // repaints it in place.
        $matcher = $plugin->getGalleryMatcher();
        $repository = $plugin->getRepository();
        // Drops the in-request memoization; the file's new mtime changes the
        // scan fingerprint, so this reads fresh rather than from cache.
        $repository->flush();
        $updated = $repository->getById($componentId) ?? $component;
        $components = $repository->getAll();

        return $this->asSuccess($message, [
            'componentId' => $component->id,
            'status' => $status,
            'entryTypeName' => $matcher->matchedEntryType($updated),
            'inGallery' => $matcher->isReadyForEditors($updated),
            'galleryReadyCount' => $matcher->countReadyForEditors($components),
            'writes' => $this->cpWrites(),
        ]);
    }

    /**
     * Clears the “changed from the control panel” banner, for one file or all.
     * The files themselves are untouched — this only says “I have seen it”.
     */
    public function actionMarkReviewed(): Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(false);

        $relative = $this->request->getBodyParam('file');
        $journal = Plugin::getInstance()->getWriteJournal();

        if (is_string($relative) && $relative !== '') {
            $journal->markReviewed($this->storyAbsolutePath($relative));
        } else {
            $journal->markReviewed();
        }

        return $this->asSuccess(data: ['writes' => $this->cpWrites()]);
    }

    /**
     * Journal entries as the template may show them: path relative to the
     * templates root, the kind of write, and when.
     *
     * @return array<int, array{file: string, action: string, time: int}>
     */
    private function cpWrites(): array
    {
        $root = rtrim(str_replace('\\', '/', \Craft::$app->getPath()->getSiteTemplatesPath()), '/') . '/';
        $rows = [];

        foreach (Plugin::getInstance()->getWriteJournal()->entries() as $absolute => $entry) {
            $normalized = str_replace('\\', '/', $absolute);
            $rows[] = [
                'file' => str_starts_with($normalized, $root) ? substr($normalized, strlen($root)) : basename($normalized),
                'action' => (string)($entry['action'] ?? ''),
                'time' => (int)($entry['time'] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * Story paths are stored relative to the templates root and must stay that
     * way in the CP; this is the one place they become absolute again.
     */
    private function storyAbsolutePath(string $relative): string
    {
        return rtrim(\Craft::$app->getPath()->getSiteTemplatesPath(), '/\\')
            . DIRECTORY_SEPARATOR
            . ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $relative), DIRECTORY_SEPARATOR);
    }
}
