<?php

declare(strict_types=1);

use Bpmore\Sweep\Content\Fingerprint;
use Bpmore\Sweep\Content\Scope;
use Bpmore\Sweep\Engine\Mode;
use Bpmore\Sweep\Engine\Query;
use Bpmore\Sweep\Jobs\ApplySweep;
use Bpmore\Sweep\Sweeps\Applier;
use Bpmore\Sweep\Sweeps\Status;
use Bpmore\Sweep\Sweeps\Sweep;
use Bpmore\Sweep\Sweeps\Sweeps;
use Bpmore\Sweep\Sweeps\SweepStore;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Statamic\Events\EntrySaved;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Facades\User;
use Statamic\Git\CommitJob;
use Statamic\Git\Subscriber as GitSubscriber;

beforeEach(function () {
    config(['sweep.path' => $this->sweepPath = storage_path('framework/testing/sweep-'.uniqid())]);

    Collection::make('pages')->save();
    Blueprint::make('page')->setNamespace('collections.pages')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'body', 'field' => ['type' => 'bard', 'sets' => ['main' => ['sets' => [
            'quote' => ['fields' => [['handle' => 'text', 'field' => ['type' => 'text']]]],
        ]]]]],
        ['handle' => 'rows', 'field' => ['type' => 'grid', 'fields' => [
            ['handle' => 'blocks', 'field' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => [
                'line' => ['fields' => [['handle' => 'words', 'field' => ['type' => 'text']], ['handle' => 'note', 'field' => ['type' => 'text']]]],
            ]]]]],
        ]]],
    ]])->save();

    $this->admin = User::make()->id('admin')->email('admin@example.com')->makeSuper()->save();
});

afterEach(fn () => File::deleteDirectory($this->sweepPath));

function makePage(string $id, array $data): void
{
    Entry::make()->id($id)->collection('pages')->slug($id)->data($data)->save();
}

function previewSweep(string $find = 'Acme', string $replace = 'Apex', Mode $mode = Mode::Literal, ?Scope $scope = null): Sweep
{
    return app(Sweeps::class)->start(new Query($find, $replace, $mode), $scope ?? new Scope, null, now: true);
}

function applySweep(Sweep $sweep, $user = null): Sweep
{
    expect(app(Sweeps::class)->apply($sweep, $user, now: true))->toBeTrue();

    return app(SweepStore::class)->find($sweep->id);
}

function sweepOutcomes(Sweep $sweep): array
{
    return collect(iterator_to_array(app(SweepStore::class)->records($sweep)))->pluck('outcome', 'reference')->all();
}

function stopApplyBookkeeping(string $directory, Closure $afterWrite, int $chunk = 1): void
{
    $files = new class($afterWrite, $chunk) extends Filesystem
    {
        public bool $armed = true;

        public function __construct(private readonly Closure $afterWrite, private readonly int $chunk) {}

        public function put($path, $contents, $lock = false)
        {
            // Stop the first matching write, then allow recovery to proceed.
            if ($this->armed && str_starts_with(basename($path), sprintf('items-%04d.yaml', $this->chunk)) && ($this->afterWrite)()) {
                $this->armed = false;

                return false;
            }

            return parent::put($path, $contents, $lock);
        }
    };

    app()->instance(SweepStore::class, new SweepStore($directory, $files));
}

it('undoes only the content saved before apply stopped halfway through a chunk', function () {
    foreach (['p1', 'p2', 'p3', 'p4'] as $id) {
        makePage($id, ['title' => "Acme {$id}"]);
    }

    $preview = previewSweep();
    stopApplyBookkeeping($this->sweepPath, fn () => Entry::find('p2')->get('title') === 'Apex p2');
    $sweeps = app(Sweeps::class);
    $store = app(SweepStore::class);

    expect(fn () => $sweeps->apply($preview, null, now: true))->toThrow(RuntimeException::class, 'Could not save');

    $failed = $store->find($preview->id);
    expect($failed->status)->toBe(Status::Failed)
        ->and($sweeps->undoable($failed))->toBeTrue()
        ->and(Entry::find('p1')->get('title'))->toBe('Apex p1')
        ->and(Entry::find('p2')->get('title'))->toBe('Apex p2')
        ->and(Entry::find('p3')->get('title'))->toBe('Acme p3')
        ->and(Entry::find('p4')->get('title'))->toBe('Acme p4');

    // The chunk is still the preview. Only the first save has a receipt.
    $this->actingAs($this->admin)->get(cp_route('sweep.sweeps.show', $preview->id))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sweep.status', 'failed')
            ->where('sweep.working', false)
            ->where('mayUndo', true)
            ->where('sweep.undoable', true)
            ->where('items.data.0.outcome', Applier::APPLIED)
            ->where('items.data.1.outcome', Applier::INTERRUPTED)
            ->where('items.data.2.outcome', null));

    expect($sweeps->undo($failed, null, now: true))->toBeTrue();
    $finished = $store->find($preview->id);

    expect($finished->status)->toBe(Status::Undone)
        ->and($store->hasApplyRecords($preview->id))->toBeFalse()
        ->and($finished->undoTally[Applier::RESTORED])->toBe(2);
    foreach (['p1', 'p2', 'p3', 'p4'] as $id) {
        expect(Entry::find($id)->get('title'))->toBe("Acme {$id}");
    }
});

it('offers undo for a finished chunk when the next chunk cannot start', function () {
    for ($i = 0; $i <= SweepStore::CHUNK; $i++) {
        makePage(sprintf('page-%03d', $i), ['title' => "Acme {$i}"]);
    }
    $preview = previewSweep();
    stopApplyBookkeeping($this->sweepPath, fn () => true, chunk: 2);
    $sweeps = app(Sweeps::class);
    $store = app(SweepStore::class);

    expect(fn () => $sweeps->apply($preview, null, now: true))->toThrow(RuntimeException::class, 'Could not save');
    $failed = $store->find($preview->id);
    expect($failed->status)->toBe(Status::Failed)
        ->and($store->hasApplyRecords($preview->id))->toBeFalse()
        ->and($failed->applyTally[Applier::APPLIED])->toBe(SweepStore::CHUNK)
        ->and(Entry::find('page-000')->get('title'))->toBe('Apex 0')
        ->and(Entry::find('page-100')->get('title'))->toBe('Acme 100')
        ->and($sweeps->undoable($failed))->toBeTrue()
        ->and($sweeps->undo($failed, null, now: true))->toBeTrue()
        ->and($store->find($preview->id)->undoTally[Applier::RESTORED])->toBe(SweepStore::CHUNK)
        ->and(Entry::find('page-000')->get('title'))->toBe('Acme 0');
});

it('reconciles a stopped worker without saving the same entry again', function () {
    foreach (['p1', 'p2', 'p3'] as $id) {
        makePage($id, ['title' => "Acme {$id}"]);
    }

    $preview = previewSweep('Acme', 'Acme plus');
    Queue::fake([ApplySweep::class]);
    stopApplyBookkeeping($this->sweepPath, fn () => Entry::find('p2')->get('title') === 'Acme plus p2');
    $sweeps = app(Sweeps::class);
    $store = app(SweepStore::class);
    $saved = [];
    Event::listen(EntrySaved::class, function (EntrySaved $event) use (&$saved) {
        $saved[] = $event->entry->id();
    });
    expect($sweeps->apply($preview, null))->toBeTrue();

    // Stop the worker before its outer failure handler can set the status.
    expect(fn () => app(Applier::class)->apply($preview->id, null))->toThrow(RuntimeException::class, 'Could not save');
    $stopped = $store->find($preview->id);
    expect($stopped->status)->toBe(Status::Applying)
        ->and($sweeps->undoable($stopped))->toBeTrue();

    $store->withWriteLock($preview->id, function () use ($stopped, $sweeps) {
        expect($sweeps->undoable($stopped))->toBeFalse()
            ->and($sweeps->undo($stopped, null, now: true))->toBeFalse()
            ->and($sweeps->runApply($stopped->id, null))->toBeFalse();
    });

    $this->actingAs($this->admin)->get(cp_route('sweep.sweeps.show', $preview->id))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sweep.status', 'failed')
            ->where('sweep.working', false)
            ->where('sweep.undoable', true));

    (new ApplySweep($preview->id, null))->handle($sweeps);
    $finished = $store->find($preview->id);

    expect($saved)->toBe(['p1', 'p2', 'p3'])
        ->and($finished->status)->toBe(Status::Applied)
        ->and($finished->applyTally[Applier::APPLIED])->toBe(3)
        ->and($sweeps->undo($finished, null, now: true))->toBeTrue();
    foreach (['p1', 'p2', 'p3'] as $id) {
        expect(Entry::find($id)->get('title'))->toBe("Acme {$id}");
    }
});

it('keeps preview choices and restores a long field after a late request and an interrupted save', function () {
    $original = 'Acme '.str_repeat('word ', 1000).'Acme';
    makePage('p1', ['title' => $original]);
    makePage('p2', ['title' => 'Acme two']);
    $preview = previewSweep('Acme', 'Acme plus');
    stopApplyBookkeeping($this->sweepPath, fn () => str_starts_with(Entry::find('p1')->get('title'), 'Acme plus'));
    $sweeps = app(Sweeps::class);
    $store = app(SweepStore::class);

    expect($sweeps->select($preview, 0, false, 0, 1))->toBeTrue()
        ->and($sweeps->select($preview, 1, false, null, null))->toBeTrue();
    expect(fn () => $sweeps->apply($preview, null, now: true))->toThrow(RuntimeException::class, 'Could not save');

    expect($sweeps->select($preview, 0, true, 0, 1))->toBeFalse()
        ->and(Entry::find('p1')->get('title'))->toBe('Acme plus '.substr($original, 5))
        ->and($sweeps->undo($store->find($preview->id), null, now: true))->toBeTrue()
        ->and(Entry::find('p1')->get('title'))->toBe($original)
        ->and(Entry::find('p2')->get('title'))->toBe('Acme two');
});

it('finds a renamed term to undo after apply stops before recording the save', function () {
    Taxonomy::make('tags')->save();
    Term::make()->taxonomy('tags')->slug('acme')->dataForLocale('default', ['title' => 'Acme'])->save();

    $preview = previewSweep('acme', 'Apex Systems', scope: new Scope(collections: [], slugs: true));
    stopApplyBookkeeping($this->sweepPath, fn () => Term::find('tags::apex-systems') !== null);
    $sweeps = app(Sweeps::class);
    $store = app(SweepStore::class);

    expect(fn () => $sweeps->apply($preview, null, now: true))->toThrow(RuntimeException::class, 'Could not save');
    expect(Term::find('tags::apex-systems')?->slug())->toBe('apex-systems')
        ->and($sweeps->undo($store->find($preview->id), null, now: true))->toBeTrue();
    expect(Term::find('tags::acme')?->slug())->toBe('acme')
        ->and($store->find($preview->id)->undoTally[Applier::RESTORED])->toBe(1);
});

it('preserves an independent edit when recovery cannot confirm the planned save', function () {
    makePage('p1', ['title' => 'Acme one']);
    $preview = previewSweep();
    Queue::fake([ApplySweep::class, CommitJob::class]);
    $sweeps = app(Sweeps::class);
    $store = app(SweepStore::class);
    expect($sweeps->apply($preview, null))->toBeTrue();

    $intent = $store->readChunk($preview->id, 1)[0];
    $intent['reference_after'] = $intent['reference'];
    $intent['changes'][0]['after_hash'] = SweepStore::hash('Apex one');
    $store->writeApplyRecord($preview->id, 1, 0, $intent);
    Entry::find('p1')->set('title', 'Revised by an editor')->save();
    config(['statamic.git.enabled' => true, 'statamic.git.automatic' => true]);

    (new ApplySweep($preview->id, null))->handle($sweeps);
    $finished = $store->find($preview->id);

    expect($finished->applyTally[Applier::APPLIED])->toBe(0)
        ->and($finished->applyTally[Applier::INTERRUPTED])->toBe(1)
        ->and($sweeps->undo($finished, null, now: true))->toBeTrue()
        ->and($store->find($preview->id)->undoTally[Applier::CONFLICT])->toBe(1)
        ->and(Entry::find('p1')->get('title'))->toBe('Revised by an editor');
    Queue::assertNotPushed(CommitJob::class);
});

it('leaves an unrelated term at the planned new address untouched', function () {
    Taxonomy::make('tags')->save();
    Term::make()->taxonomy('tags')->slug('acme')->dataForLocale('default', ['title' => 'Original'])->save();
    $preview = previewSweep('acme', 'apex', scope: new Scope(collections: [], slugs: true));
    Queue::fake([ApplySweep::class]);
    $sweeps = app(Sweeps::class);
    $store = app(SweepStore::class);
    expect($sweeps->apply($preview, null))->toBeTrue();

    $intent = $store->readChunk($preview->id, 1)[0];
    $intent['reference_after'] = 'term::tags::apex::default';
    $intent['changes'][0]['after_hash'] = SweepStore::hash('apex');
    $intent['renamed_term_fingerprint'] = Fingerprint::of(['title' => 'Original', 'slug' => 'apex']);
    $store->writeApplyRecord($preview->id, 1, 0, $intent);

    Term::find('tags::acme')->delete();
    Term::make()->taxonomy('tags')->slug('apex')->dataForLocale('default', ['title' => 'New term'])->save();

    (new ApplySweep($preview->id, null))->handle($sweeps);
    $finished = $store->find($preview->id);

    expect($finished->applyTally[Applier::APPLIED])->toBe(0)
        ->and($finished->applyTally[Applier::INTERRUPTED])->toBe(1)
        ->and($sweeps->undo($finished, null, now: true))->toBeTrue()
        ->and(Term::find('tags::apex')?->title())->toBe('New term');
});

it('changes only the bold text in Bard and keeps the mark, end to end: acceptance 1', function () {
    $body = [['type' => 'paragraph', 'content' => [
        ['type' => 'text', 'text' => 'We are '],
        ['type' => 'text', 'text' => 'Acme', 'marks' => [['type' => 'bold']]],
        ['type' => 'text', 'text' => '.'],
    ]]];
    makePage('p1', ['title' => 'Home', 'body' => $body]);

    $sweep = applySweep(previewSweep());

    $expected = $body;
    $expected[0]['content'][1]['text'] = 'Apex';

    expect($sweep->status)->toBe(Status::Applied)
        ->and(Entry::find('p1')->get('body'))->toBe($expected)
        ->and($sweep->applyTally['applied'])->toBe(1);
});

it('leaves a split match unchanged, end to end: acceptance 2', function () {
    $body = [['type' => 'paragraph', 'content' => [
        ['type' => 'text', 'text' => 'Acme', 'marks' => [['type' => 'link', 'attrs' => ['href' => '/x']]]],
        ['type' => 'text', 'text' => ' Corporation'],
    ]]];
    makePage('p1', ['title' => 'Home', 'body' => $body]);

    $sweep = previewSweep('Acme Corporation', 'Apex Inc');
    expect($sweep->tally->splits)->toBe(1);

    $sweep = applySweep($sweep);

    expect(Entry::find('p1')->get('body'))->toBe($body)
        ->and(sweepOutcomes($sweep))->toBe(['entry::p1' => Applier::DESELECTED]);
});

it('replaces in a Replicator set in a Grid row and leaves the siblings, end to end: acceptance 3', function () {
    $rows = [['id' => 'r1', 'blocks' => [['id' => 's1', 'type' => 'line', 'enabled' => true, 'words' => 'Acme words', 'note' => 'Keep me']]]];
    makePage('p1', ['title' => 'Plain', 'rows' => $rows]);

    applySweep(previewSweep());

    $expected = $rows;
    $expected[0]['blocks'][0]['words'] = 'Apex words';

    expect(Entry::find('p1')->get('rows'))->toBe($expected)
        ->and(Entry::find('p1')->get('title'))->toBe('Plain');
});

it('skips and flags an entry edited between preview and apply: acceptance 4', function () {
    makePage('edited', ['title' => 'Acme one']);
    makePage('untouched', ['title' => 'Acme two']);
    $sweep = previewSweep();

    // An editor changes a different field of one entry, one Sweep has no
    // match in.
    Entry::find('edited')->set('body', [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'New words']]]])->save();

    $sweep = applySweep($sweep);

    expect(sweepOutcomes($sweep))->toBe(['entry::edited' => Applier::CHANGED, 'entry::untouched' => Applier::APPLIED])
        ->and(Entry::find('edited')->get('title'))->toBe('Acme one')
        ->and(Entry::find('untouched')->get('title'))->toBe('Apex two')
        ->and($sweep->applyTally[Applier::CHANGED])->toBe(1);
});

it('fills in capture groups when applied: acceptance 8', function () {
    makePage('p1', ['title' => 'Call 555-1234']);

    applySweep(previewSweep('(\d{3})-(\d{4})', '$1.$2', Mode::Regex));

    expect(Entry::find('p1')->get('title'))->toBe('Call 555.1234');
});

it('applies only the matches and items left selected', function () {
    makePage('p1', ['title' => 'Acme Acme Acme']);
    makePage('p2', ['title' => 'Acme']);
    $sweep = previewSweep();

    app(SweepStore::class)->updateChunk($sweep->id, 1, function (array $records) {
        $records[0]['changes'][0]['hits'][1]['selected'] = false;
        $records[1]['selected'] = false;

        return $records;
    });

    $sweep = applySweep($sweep);

    expect(Entry::find('p1')->get('title'))->toBe('Apex Acme Apex')
        ->and(Entry::find('p2')->get('title'))->toBe('Acme')
        ->and(sweepOutcomes($sweep))->toBe(['entry::p1' => Applier::APPLIED, 'entry::p2' => Applier::DESELECTED]);
});

it('saves through Statamic, so events run, as the person applying', function () {
    makePage('p1', ['title' => 'Acme']);
    $sweep = previewSweep();
    Event::fake([EntrySaved::class]);

    applySweep($sweep, $this->admin);

    Event::assertDispatched(EntrySaved::class, fn (EntrySaved $e) => $e->entry->id() === 'p1');

    expect(Entry::find('p1')->get('updated_by'))->toBe('admin');
});

it('records a revision with the sweep\'s message where the collection keeps them', function () {
    config(['statamic.editions.pro' => true, 'statamic.revisions.enabled' => true, 'statamic.revisions.path' => $this->sweepPath.'/revisions']);
    Collection::find('pages')->revisionsEnabled(true)->save();
    makePage('p1', ['title' => 'Acme']);

    applySweep(previewSweep(), $this->admin);

    $revision = Entry::find('p1')->latestRevision();

    expect($revision)->not->toBeNull()
        ->and($revision->message())->toBe('Sweep: Acme → Apex')
        ->and($revision->user()?->id())->toBe('admin');
});

it('skips an entry with unpublished changes, which would overwrite the sweep when published', function () {
    config(['statamic.editions.pro' => true, 'statamic.revisions.enabled' => true, 'statamic.revisions.path' => $this->sweepPath.'/revisions']);
    Collection::find('pages')->revisionsEnabled(true)->save();
    makePage('p1', ['title' => 'Acme']);
    $sweep = previewSweep();
    Entry::find('p1')->makeWorkingCopy()->save();

    $sweep = applySweep($sweep);

    expect(sweepOutcomes($sweep))->toBe(['entry::p1' => Applier::WORKING_COPY])
        ->and(Entry::find('p1')->get('title'))->toBe('Acme');
});

it('makes one Git commit for a 200-item sweep, with the sweep\'s message: acceptance 7', function () {
    for ($i = 1; $i <= 200; $i++) {
        makePage("p{$i}", ['title' => "Acme {$i}"]);
    }
    $sweep = previewSweep();

    // Statamic subscribes its Git listener at boot on Pro sites; this test
    // turns Pro and Git on afterwards, so it subscribes the same way.
    config(['statamic.editions.pro' => true, 'statamic.git.enabled' => true, 'statamic.git.automatic' => true]);
    Event::subscribe(GitSubscriber::class);
    Queue::fake([CommitJob::class]);

    $sweep = applySweep($sweep, $this->admin);

    expect($sweep->applyTally[Applier::APPLIED])->toBe(200);
    Queue::assertPushed(CommitJob::class, 1);
    Queue::assertPushed(CommitJob::class, fn (CommitJob $job) => $job->message === 'Sweep: Acme → Apex');

    // And Git automation is back on afterwards, for every other save.
    // (Saving again would not show it: CommitJob is unique while one is
    // pending, so Statamic itself folds a second save into the first.)
    $gitListeners = collect(app('events')->getRawListeners()[EntrySaved::class] ?? [])
        ->filter(fn ($listener) => $listener === GitSubscriber::class.'@commit');

    expect($gitListeners)->toHaveCount(1);
});

it('refuses to apply a sweep twice, or one that is not a preview', function () {
    makePage('p1', ['title' => 'Acme']);
    $sweep = applySweep(previewSweep());

    expect(app(Sweeps::class)->apply($sweep, null, now: true))->toBeFalse()
        ->and(Entry::find('p1')->get('title'))->toBe('Apex');
});

it('marks an entry deleted since the preview as missing', function () {
    makePage('p1', ['title' => 'Acme']);
    $sweep = previewSweep();
    Entry::find('p1')->delete();

    expect(sweepOutcomes(applySweep($sweep)))->toBe(['entry::p1' => Applier::MISSING]);
});
