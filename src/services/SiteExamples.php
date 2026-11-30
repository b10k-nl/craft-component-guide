<?php

namespace b10k\componentguide\services;

use b10k\componentguide\helpers\BlockOwners;
use b10k\componentguide\models\ComponentDefinition;
use b10k\componentguide\models\RenderResult;
use b10k\componentguide\models\StoryDefinition;
use b10k\componentguide\Plugin;
use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\Entry;
use yii\base\Component;

/**
 * A preview for a block that has no story yet, made from a block already on
 * the site.
 *
 * Right after install a library is a list of names: the templates are there,
 * the entry types are there, the pages are full of blocks — and every card is
 * empty until someone writes stories. This renders the first block of the
 * component's entry type that sits on a live page the viewer may open, through
 * the same template the site renders it with. Nothing is invented and nothing
 * is saved.
 *
 * It stands in for a story only while there is none. It is not offered to
 * editors as a card they can add (the gallery shows it greyed out), has no
 * Controls and cannot be reviewed: it is someone's real content, not a case
 * the developer chose.
 */
class SiteExamples extends Component
{
    /** Story id of the preview made from the site. Underscore: no story file can produce it. */
    public const STORY_ID = '_site';

    /** Blocks looked at, at most, before giving up on finding one to show. */
    private const CANDIDATES = 50;

    /** @var array<string, array{block: Entry, root: ElementInterface}|false> */
    private array $found = [];

    /**
     * The stand-in story, or null when the component has a story file of its
     * own (even a broken one — its errors are what to show then) or no block
     * on the site to show.
     */
    public function story(ComponentDefinition $component): ?StoryDefinition
    {
        if ($component->isDocumented || $this->example($component) === null) {
            return null;
        }

        return new StoryDefinition(self::STORY_ID, 'From your site', 'From your site');
    }

    /**
     * The block shown, and the page it is on.
     *
     * @return array{block: Entry, root: ElementInterface}|null
     */
    public function example(ComponentDefinition $component): ?array
    {
        if (!array_key_exists($component->id, $this->found)) {
            $this->found[$component->id] = $this->find($component) ?? false;
        }

        return $this->found[$component->id] ?: null;
    }

    public function render(ComponentDefinition $component): RenderResult
    {
        $example = $this->example($component);
        if ($example === null) {
            return RenderResult::failure('No page holds this block yet.');
        }

        $plugin = Plugin::getInstance();
        $binding = $plugin->getContractInspector()->bindings(
            [$component],
            Craft::$app->getPath()->getSiteTemplatesPath(),
        )[$component->id] ?? null;

        // The way the site renders it: through the adapter when there is one
        // (the component itself takes plain values), the template itself when
        // it reads the block.
        if ($binding !== null && !$binding->selfReading && $binding->adapterPath !== '') {
            $template = $binding->adapterPath;
        } else {
            $template = $component->templatePath;
        }
        $root = $binding !== null && $binding->blockRoot !== '' ? $binding->blockRoot : 'block';

        $variables = [$root => $example['block']];
        if ($root !== 'entry' && $example['root'] instanceof Entry) {
            // Block templates now and then read the page they are on.
            $variables['entry'] = $example['root'];
        }

        return $plugin->getPreviewRenderer()->renderWith($component, $template, $variables);
    }

    /**
     * @return array{block: Entry, root: ElementInterface}|null
     */
    private function find(ComponentDefinition $component): ?array
    {
        $plugin = Plugin::getInstance();
        $user = Craft::$app->getUser()->getIdentity();
        $handle = $plugin->getGalleryMatcher()->matchedEntryTypeHandle($component);
        $entryType = $handle !== null ? Craft::$app->getEntries()->getEntryTypeByHandle($handle) : null;
        if ($user === null || $entryType === null) {
            return null;
        }

        try {
            $blocks = Entry::find()
                ->typeId($entryType->id)
                ->status(null)
                ->site('*')
                ->unique()
                ->preferSites([Craft::$app->getSites()->getCurrentSite()->id])
                ->orderBy(['elements.id' => SORT_ASC])
                ->limit(self::CANDIDATES)
                ->all();
        } catch (\Throwable $e) {
            Craft::warning('Component Guide could not look up blocks: ' . $e->getMessage(), 'component-guide');
            return null;
        }

        $usage = $plugin->getBlockUsage();
        $elements = Craft::$app->getElements();
        $fallback = null;
        foreach ($blocks as $block) {
            if ($block->getStatus() === Element::STATUS_DISABLED) {
                continue;
            }
            $root = BlockOwners::roots([$block], $usage->owners(...))[0]['root'] ?? null;
            if (!$root instanceof ElementInterface || !$elements->canView($root, $user)) {
                continue;
            }
            // A live page first; a disabled one only when nothing else has the block.
            if (in_array($root->getStatus(), [Entry::STATUS_LIVE, Element::STATUS_ENABLED], true)) {
                return ['block' => $block, 'root' => $root];
            }
            $fallback ??= ['block' => $block, 'root' => $root];
        }

        return $fallback;
    }
}
