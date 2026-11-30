<?php

namespace b10k\componentguide\services;

use b10k\componentguide\models\ComponentDefinition;
use b10k\componentguide\models\ScanError;
use b10k\componentguide\models\Settings;
use b10k\componentguide\models\StoryDefinition;
use b10k\componentguide\Plugin;
use Craft;
use craft\fields\Matrix;
use yii\base\Component;
use yii\caching\TagDependency;

/**
 * Single entry point for discovered components.
 *
 * Centralizes access, counting, grouping and searching. Two cache layers:
 *
 *  1. Request memoization — the scan runs at most once per request.
 *  2. Persistent cache (Craft's cache component) — keyed by a filesystem
 *     fingerprint (story-file paths + mtimes), so it invalidates automatically
 *     the moment any story or template changes. Computing the fingerprint only
 *     walks and stats the tree; the expensive part (require + parse of every
 *     story file) is skipped on a hit. Disable via `enableScanCache`.
 */
class ComponentRepository extends Component
{
    /** Persistent cache TTL, seconds. Correctness comes from the fingerprint;
     *  the TTL only bounds how long stale keys linger in the cache backend. */
    private const CACHE_TTL = 3600;

    private const CACHE_KEY_PREFIX = 'component-guide:scan:';

    /**
     * Tag on every cached scan, so the whole set can be dropped at once — by
     * the Utilities → Caches entry, and on uninstall. Without it the only way
     * to clear our data would be Craft's global “clear everything”.
     */
    public const CACHE_TAG = 'component-guide';

    /**
     * Sources whose code determines the *shape and semantics* of a cached scan
     * result (which templates are listed, how groups are named, what the
     * models hold). Their mtimes go into the cache key, so editing the scanner
     * or a parser invalidates stale entries by itself — during development and
     * after a `composer update` alike. A hand-maintained version constant kept
     * getting forgotten; the filesystem already knows.
     */
    private const CACHE_SCHEMA_SOURCES = [
        __DIR__ . '/ComponentScanner.php',
        __DIR__ . '/StoryParser.php',
        __DIR__ . '/TwigStoryLoader.php',
    ];

    /** @var ComponentDefinition[]|null */
    private ?array $components = null;

    /** @var array<string, ComponentDefinition> */
    private array $byId = [];

    /** @var ScanError[] */
    private array $errors = [];

    /** @var array<string, array{label: ?string, description: ?string, marker: string, group?: string}> Marker-file metadata keyed by directory relative to the scan root. */
    private array $groupMeta = [];

    public function __construct(private ComponentScanner $scanner, array $config = [])
    {
        parent::__construct($config);
    }

    /**
     * @return ComponentDefinition[]
     */
    public function getAll(): array
    {
        if ($this->components === null) {
            $this->load();
        }
        return $this->components ?? [];
    }

    /**
     * @return ScanError[] Global (non-component-specific) scan errors.
     */
    public function getErrors(): array
    {
        if ($this->components === null) {
            $this->load();
        }
        return $this->errors;
    }

    public function getById(string $id): ?ComponentDefinition
    {
        $this->getAll();
        return $this->byId[$id] ?? null;
    }

    public function getStory(string $componentId, string $storyId): ?StoryDefinition
    {
        return $this->getById($componentId)?->getStory($storyId);
    }

    public function componentCount(): int
    {
        return count($this->getAll());
    }

    public function storyCount(): int
    {
        return array_sum(array_map(static fn(ComponentDefinition $c) => $c->storyCount(), $this->getAll()));
    }

    public function hasErrors(): bool
    {
        if ($this->getErrors() !== []) {
            return true;
        }
        foreach ($this->getAll() as $component) {
            if ($component->hasErrors()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string, ComponentDefinition[]> Components keyed by group, groups sorted.
     */
    public function getGrouped(): array
    {
        $groups = [];
        foreach ($this->getAll() as $component) {
            $groups[$component->effectiveGroup()][] = $component;
        }
        uksort($groups, static fn($a, $b) => strcasecmp($a, $b));
        return $groups;
    }

    /**
     * Marker-file metadata (label/description) keyed by group name as used by
     * {@see getGrouped()}: the composed, hierarchy-aware group name of the
     * marker's own folder (e.g. "Components / Cards").
     *
     * @return array<string, array{label: ?string, description: ?string, marker: string, group?: string}>
     */
    public function getGroupMeta(): array
    {
        $this->getAll();

        $byGroup = [];
        foreach ($this->groupMeta as $dir => $meta) {
            $byGroup[$meta['group'] ?? $meta['label'] ?? ($dir === '' ? 'Ungrouped' : $dir)] = $meta;
        }

        return $byGroup;
    }

    /**
     * Number of block templates found by name alone (no story, no marker) —
     * see ComponentScanner::discoverBlocks().
     */
    public function foundOnSiteCount(): int
    {
        return count(array_filter(
            $this->getAll(),
            static fn(ComponentDefinition $c) => $c->foundOnSite,
        ));
    }

    /**
     * Match keys of the entry types the site's Matrix fields accept: the names
     * a block template can carry. Sorted, so the cache key does not change
     * with the order Craft happens to return fields in.
     *
     * Never fatal: without a database (a console command, a broken install)
     * the guide is simply what the folders say.
     *
     * @return string[]
     */
    private function blockTypeKeys(): array
    {
        try {
            $keys = [];
            foreach (Craft::$app->getFields()->getAllFields() as $field) {
                if (!$field instanceof Matrix) {
                    continue;
                }
                foreach ($field->getEntryTypes() as $entryType) {
                    $keys[GalleryMatcher::matchKey((string)$entryType->handle)] = true;
                }
            }
        } catch (\Throwable $e) {
            Craft::warning('Component Guide could not read the Matrix fields: ' . $e->getMessage(), 'component-guide');
            return [];
        }

        $keys = array_keys($keys);
        sort($keys);

        return $keys;
    }

    /**
     * Number of story-less components discovered through marker files.
     */
    public function undocumentedCount(): int
    {
        return count(array_filter(
            $this->getAll(),
            static fn(ComponentDefinition $c) => !$c->isDocumented,
        ));
    }

    /**
     * Drops every cached scan (all sites, all settings permutations).
     */
    public static function invalidateCache(): void
    {
        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG);
    }

    /**
     * Forget the memoized scan (e.g. after settings change within a request).
     */
    public function flush(): void
    {
        $this->components = null;
        $this->byId = [];
        $this->errors = [];
        $this->groupMeta = [];
    }

    private function load(): void
    {
        $settings = $this->settings();
        $templatesRoot = Craft::$app->getPath()->getSiteTemplatesPath();

        // Stories come in two formats: PHP (the configured suffix) and Twig
        // (see Settings::twigStorySuffix()).
        $suffixes = array_unique([
            $settings->storySuffix,
            $settings->twigStorySuffix(),
        ]);

        $result = null;
        $cacheKey = null;
        $blockKeys = $this->blockTypeKeys();

        if ($settings->enableScanCache) {
            $fingerprint = $this->scanner->fingerprint($templatesRoot, $settings->componentPath, $suffixes, $blockKeys);
            $cacheKey = self::CACHE_KEY_PREFIX . md5(json_encode([
                $this->schemaFingerprint(),
                $templatesRoot,
                $settings->componentPath,
                $suffixes,
                $fingerprint,
                $blockKeys,
            ]));

            $cached = Craft::$app->getCache()->get($cacheKey);
            if (is_array($cached) && isset($cached['components'], $cached['errors'])) {
                $result = $cached;
            }
        }

        if ($result === null) {
            $result = $this->scanner->scan($templatesRoot, $settings->componentPath, $suffixes, $blockKeys);

            if ($cacheKey !== null) {
                $this->cacheResult($cacheKey, $result);
            }
        }

        $this->components = $result['components'];
        $this->errors = $result['errors'];
        // Cache entries written before marker support lack the key.
        $this->groupMeta = $result['groupMeta'] ?? [];

        $this->byId = [];
        foreach ($this->components as $component) {
            $this->byId[$component->id] = $component;
        }
    }

    /**
     * Cheap token for "the code that produced this result" — see
     * {@see CACHE_SCHEMA_SOURCES}. Memoized per request; three stat() calls.
     */
    /**
     * Writes a scan result to the persistent cache, and never lets that write
     * take the page down with it.
     *
     * A Twig story is rendered, and whatever it puts in `args` is kept as it
     * is. That is deliberate — the README allows an element or an element query
     * in a story the developer trusts, because a live element is often the only
     * honest way to preview a component built around one. But an element query
     * carries event handlers, and a handler is a closure: `serialize()` refuses
     * it, and Yii's cache serializes without catching.
     *
     * Found on a real project: one story holding a query turned the whole
     * Component Guide section into an uncaught exception on every request. The
     * cache is an optimization, so the rule is simply that an optimization may
     * not break the page — if the result will not serialize, the scan just runs
     * again next request.
     *
     * It is not silent about it, though. Something the developer wrote made the
     * guide slower, so the guide says which story and what to do about it.
     *
     * @param array{components: ComponentDefinition[], errors: ScanError[], groupMeta?: array<string, mixed>} $result
     */
    private function cacheResult(string $cacheKey, array &$result): void
    {
        try {
            Craft::$app->getCache()->set(
                $cacheKey,
                $result,
                self::CACHE_TTL,
                new TagDependency(['tags' => [self::CACHE_TAG]]),
            );
        } catch (\Throwable $e) {
            [$component, $story] = $this->firstUnserializableStory($result['components']);

            $result['errors'][] = new ScanError(
                ScanError::SCAN_CACHE_SKIPPED,
                $story === null
                    ? 'The scan cache is off: this scan result cannot be serialized.'
                    // Concatenation and \u escapes, never interpolation: a curly
                    // quote next to a variable puts its bytes inside the name.
                    : 'The scan cache is off: story ' . "\u{201C}" . $story->title . "\u{201D}"
                        . ' holds an argument that cannot be serialized.',
                $component?->storyFilePath,
                $component?->id,
                $story?->id,
                $e->getMessage(),
            );
        }
    }

    /**
     * Finds the story whose args refuse to serialize.
     *
     * Only ever called after a failed write, so the cost of serializing story
     * by story is paid in the rare case and never on the happy path. Naming the
     * story is the difference between an error the developer can act on and one
     * that only says something somewhere is wrong.
     *
     * @param ComponentDefinition[] $components
     * @return array{0: ComponentDefinition|null, 1: StoryDefinition|null}
     */
    private function firstUnserializableStory(array $components): array
    {
        foreach ($components as $component) {
            foreach ($component->stories as $story) {
                try {
                    serialize($story->args);
                } catch (\Throwable) {
                    return [$component, $story];
                }
            }
        }

        return [null, null];
    }

    private function schemaFingerprint(): string
    {
        static $token = null;

        if ($token === null) {
            $parts = [];
            foreach (self::CACHE_SCHEMA_SOURCES as $file) {
                $parts[] = basename($file) . ':' . (@filemtime($file) ?: 0);
            }
            $token = md5(implode('|', $parts));
        }

        return $token;
    }

    private function settings(): Settings
    {
        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();
        return $settings;
    }
}
