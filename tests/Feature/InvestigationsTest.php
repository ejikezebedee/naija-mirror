<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Investigation;
use App\Models\InvestigationEvidence;
use App\Services\Media\MalwareScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Investigation centre (Stage 3A): need-to-know access, encrypted evidence and sources, append-only log, audit.
 */
class InvestigationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->scanner('clean');
    }

    private function scanner(string $status): void
    {
        $this->app->instance(MalwareScanner::class, new class($status) implements MalwareScanner
        {
            public function __construct(private string $status) {}

            public function scan(string $absolutePath): array
            {
                return ['status' => $this->status, 'detail' => 'test scanner'];
            }
        });
    }

    private function file(string $bytes, string $name, string $mime = 'application/octet-stream'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'nm').'-'.$name;
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function open(\App\Models\User $lead, array $members = []): Investigation
    {
        $this->signIn($lead)->post('/admin/investigations', ['codename' => 'Operation Delta Ledger', 'summary' => 'Contract inflation at the ministry.',
            'members' => array_map(fn ($u) => $u->id, $members)])->assertSessionHasNoErrors()->assertRedirectContains('/admin/investigations/');

        return Investigation::query()->latest('id')->firstOrFail();
    }

    public function test_only_the_team_and_the_owner_can_see_an_investigation(): void
    {
        $lead = $this->staff(Role::Editor);
        $reporter = $this->staff(Role::Author);
        $otherEditor = $this->staff(Role::EditorInChief);
        $admin = $this->staff(Role::Administrator);
        $owner = $this->staff(Role::Owner);
        $inv = $this->open($lead, [$reporter]);

        $this->assertEqualsCanonicalizing([$lead->id, $reporter->id], $inv->members()->pluck('users.id')->all());
        $this->assertSame($lead->id, $inv->lead_id);

        $this->signIn($reporter)->get('/admin/investigations/'.$inv->id)->assertOk()->assertSee('Operation Delta Ledger')->assertSee('Contract inflation');
        $this->signIn($owner)->get('/admin/investigations/'.$inv->id)->assertOk();
        // Senior roles outside the team get nothing, not even a hint that it exists.
        foreach ([$otherEditor, $admin] as $outsider) {
            $this->signIn($outsider)->get('/admin/investigations/'.$inv->id)->assertNotFound();
            $this->signIn($outsider)->get('/admin/investigations')->assertOk()->assertDontSee('Operation Delta Ledger');
            $this->signIn($outsider)->post('/admin/investigations/'.$inv->id.'/notes', ['body' => 'snooping'])->assertNotFound();
        }
        $this->signIn($reporter)->get('/admin/investigations')->assertSee('Operation Delta Ledger');
        $this->signIn($owner)->get('/admin/investigations')->assertSee('Operation Delta Ledger');

        // An author cannot open one; a deactivated member loses access.
        $this->signIn($reporter)->post('/admin/investigations', ['codename' => 'Mine'])->assertForbidden();
        $reporter->forceFill(['is_active' => false])->save();
        $this->assertFalse($inv->visibleTo($reporter->fresh()));

        $this->assertTrue(AuditLog::query()->where('event', 'investigation.viewed')->where('user_id', $owner->id)->exists());
    }

    public function test_only_the_lead_or_owner_manages_the_team_and_status(): void
    {
        $lead = $this->staff(Role::Editor);
        $reporter = $this->staff(Role::Author);
        $newcomer = $this->staff(Role::Correspondent);
        $reader = $this->staff(Role::Reader);
        $inv = $this->open($lead, [$reporter]);
        $payload = ['codename' => 'Operation Delta Ledger', 'status' => 'legal', 'lead_id' => $lead->id, 'members' => [$newcomer->id]];
        $leadAdded = DB::table('investigation_user')->where('user_id', $lead->id)->value('added_at');
        $this->assertNotNull($leadAdded);

        $this->signIn($reporter)->put('/admin/investigations/'.$inv->id, $payload)->assertForbidden();
        $admin = $this->staff(Role::Administrator);
        $this->signIn($admin)->put('/admin/investigations/'.$inv->id, $payload)->assertNotFound();

        // Reader or deactivated accounts can be neither lead nor member.
        $inactive = $this->staff(Role::Editor, ['is_active' => false]);
        $this->signIn($lead)->put('/admin/investigations/'.$inv->id, ['lead_id' => $reader->id] + $payload)->assertSessionHasErrors('lead_id');
        $this->signIn($lead)->put('/admin/investigations/'.$inv->id, ['lead_id' => $inactive->id] + $payload)->assertSessionHasErrors('lead_id');
        $this->signIn($lead)->put('/admin/investigations/'.$inv->id, ['members' => [$reader->id]] + $payload)->assertSessionHasErrors('members.0');
        $this->assertSame('open', $inv->fresh()->status);

        $this->signIn($lead)->put('/admin/investigations/'.$inv->id, $payload)->assertRedirect()->assertSessionHasNoErrors();

        $inv->refresh();
        $this->assertSame('legal', $inv->status);
        $this->assertEqualsCanonicalizing([$lead->id, $newcomer->id], $inv->members()->pluck('users.id')->all(), 'removed members drop out');
        $this->assertSame($leadAdded, DB::table('investigation_user')->where('user_id', $lead->id)->value('added_at'), 'existing members keep their added date');
        $this->assertNotNull(DB::table('investigation_user')->where('user_id', $newcomer->id)->value('added_at'));
        $this->signIn($reporter)->get('/admin/investigations/'.$inv->id)->assertNotFound();
        $this->signIn($newcomer)->get('/admin/investigations/'.$inv->id)->assertOk();

        $this->signIn($lead)->put('/admin/investigations/'.$inv->id, ['status' => 'closed'] + $payload)->assertRedirect();
        $this->assertNotNull($inv->fresh()->closed_at);
        $log = AuditLog::query()->where('event', 'investigation.updated')->latest('id')->firstOrFail();
        $this->assertSame('closed', $log->context['status']);

        // The owner manages an investigation without being on its team, and handing over the lead is recorded.
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->put('/admin/investigations/'.$inv->id, ['lead_id' => $newcomer->id] + $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($newcomer->id, $inv->fresh()->lead_id);
        $this->assertSame($lead->id.'->'.$newcomer->id, AuditLog::query()->where('event', 'investigation.updated')->latest('id')->firstOrFail()->context['lead']);
    }

    public function test_only_stories_the_member_may_see_can_be_linked(): void
    {
        $editor = $this->staff(Role::Editor);
        $author = $this->staff(Role::Author);
        $embargoed = $this->article($editor, null, ['title' => 'Embargoed budget leak story']);
        $own = $this->article($author, null, ['title' => 'Author own draft']);
        $inv = $this->open($editor, [$author]);
        $this->signIn($editor)->put('/admin/investigations/'.$inv->id, ['codename' => 'X', 'status' => 'open', 'lead_id' => $author->id, 'members' => [$editor->id]])->assertSessionHasNoErrors();

        // The author is now lead: the story list holds only their own work.
        $this->signIn($author)->get('/admin/investigations/'.$inv->id)->assertOk()->assertSee('Author own draft')->assertDontSee('Embargoed budget leak story');
        $base = ['codename' => 'X', 'status' => 'open', 'lead_id' => $author->id, 'members' => [$editor->id]];
        $this->signIn($author)->put('/admin/investigations/'.$inv->id, ['article_id' => $embargoed->id] + $base)->assertSessionHasErrors('article_id');
        $this->signIn($author)->put('/admin/investigations/'.$inv->id, ['article_id' => $own->id] + $base)->assertSessionHasNoErrors();

        // A story linked by an editor is not shown to a member who may not see it.
        $inv->forceFill(['article_id' => $embargoed->id])->save();
        $this->signIn($author)->get('/admin/investigations/'.$inv->id)->assertOk()->assertDontSee('Embargoed budget leak story');
        $this->signIn($editor)->get('/admin/investigations/'.$inv->id)->assertSee('Embargoed budget leak story');
    }

    public function test_evidence_files_and_sources_are_encrypted_and_every_access_is_recorded(): void
    {
        $lead = $this->staff(Role::Editor);
        $inv = $this->open($lead);
        $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF secret ledger figures";

        $this->signIn($lead)->post('/admin/investigations/'.$inv->id.'/evidence', ['kind' => 'document', 'title' => 'Payment ledger',
            'source_ref' => 'Clerk at the ministry, call 0803 000 0000', 'file' => $this->file($pdf, 'ledger.pdf', 'application/pdf')])
            ->assertRedirect()->assertSessionHasNoErrors();

        $evidence = InvestigationEvidence::query()->firstOrFail();
        $this->assertSame('application/pdf', $evidence->mime);
        $this->assertSame(hash('sha256', $pdf), $evidence->sha256);
        $stored = Storage::disk('local')->get($evidence->file_path);
        $this->assertStringNotContainsString('secret ledger', $stored, 'file is encrypted at rest');
        $this->assertStringNotContainsString('0803', (string) DB::table('investigation_evidence')->value('source_ref'), 'source is encrypted at rest');

        // The page offers the reveal but does not show the source.
        $this->signIn($lead)->get('/admin/investigations/'.$inv->id)->assertOk()->assertSee('Payment ledger')->assertDontSee('0803 000 0000');

        $download = $this->signIn($lead)->get('/admin/investigations/'.$inv->id.'/evidence/'.$evidence->id.'/download');
        $download->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=ledger.pdf');
        $this->assertSame($pdf, $download->getContent());
        // Revealing is a deliberate form post; a plain link (or a prefetch) does nothing.
        $this->signIn($lead)->get('/admin/investigations/'.$inv->id.'/evidence/'.$evidence->id.'/source')->assertStatus(405);
        $this->assertFalse(AuditLog::query()->where('event', 'investigation.source_revealed')->exists());
        $this->signIn($lead)->post('/admin/investigations/'.$inv->id.'/evidence/'.$evidence->id.'/source')->assertOk()->assertSee('0803 000 0000');

        foreach (['investigation.evidence_added', 'investigation.evidence_downloaded', 'investigation.source_revealed'] as $event) {
            $this->assertTrue(AuditLog::query()->where('event', $event)->exists(), $event);
        }

        // Outsiders and evidence from another investigation are refused.
        $outsider = $this->staff(Role::EditorInChief);
        $this->signIn($outsider)->get('/admin/investigations/'.$inv->id.'/evidence/'.$evidence->id.'/download')->assertNotFound();
        $this->signIn($outsider)->post('/admin/investigations/'.$inv->id.'/evidence/'.$evidence->id.'/source')->assertNotFound();
        $this->signIn($outsider)->post('/admin/investigations/'.$inv->id.'/evidence', ['kind' => 'other', 'title' => 'Planted'])->assertNotFound();
        $other = $this->open($lead);
        $this->signIn($lead)->get('/admin/investigations/'.$other->id.'/evidence/'.$evidence->id.'/download')->assertNotFound();
        $this->signIn($lead)->post('/admin/investigations/'.$other->id.'/evidence/'.$evidence->id.'/source')->assertNotFound();

        // Names with non-Latin letters get a plain fallback plus the original, encoded.
        $this->signIn($lead)->post('/admin/investigations/'.$inv->id.'/evidence', ['kind' => 'document', 'title' => 'Statement',
            'file' => $this->file('Witness statement', 'Ìbàdàn ọ̀rọ̀.txt', 'text/plain')])->assertSessionHasNoErrors();
        $named = InvestigationEvidence::query()->latest('id')->firstOrFail();
        $header = (string) $this->signIn($lead)->get('/admin/investigations/'.$inv->id.'/evidence/'.$named->id.'/download')->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment; filename=', $header);
        $this->assertStringContainsString("filename*=utf-8''", $header);
    }

    public function test_unsafe_or_unscanned_files_are_refused(): void
    {
        $lead = $this->staff(Role::Editor);
        $inv = $this->open($lead);
        $url = '/admin/investigations/'.$inv->id.'/evidence';

        // A script renamed to .pdf is detected by content.
        $this->signIn($lead)->post($url, ['kind' => 'document', 'title' => 'Fake', 'file' => $this->file("<?php echo 'x';", 'ledger.pdf', 'application/pdf')])
            ->assertSessionHasErrors('file');

        $this->scanner('infected');
        $this->signIn($lead)->post($url, ['kind' => 'document', 'title' => 'Bad', 'file' => $this->file('plain words', 'notes.txt', 'text/plain')])
            ->assertSessionHasErrors('file');

        config(['media.allow_unscanned' => false]);
        $this->scanner('unavailable');
        $this->signIn($lead)->post($url, ['kind' => 'document', 'title' => 'Unchecked', 'file' => $this->file('plain words', 'notes.txt', 'text/plain')])
            ->assertSessionHasErrors('file');

        // Oversized files are refused with a clear message.
        $this->scanner('clean');
        $big = $this->file(str_repeat('a', 15 * 1024 * 1024 + 10), 'big.txt', 'text/plain');
        $this->signIn($lead)->post($url, ['kind' => 'data', 'title' => 'Too big', 'file' => $big])->assertSessionHasErrors('file');

        $this->assertSame(0, InvestigationEvidence::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('investigations'));
    }

    public function test_the_log_is_append_only(): void
    {
        $lead = $this->staff(Role::Editor);
        $inv = $this->open($lead);
        $this->signIn($lead)->post('/admin/investigations/'.$inv->id.'/notes', ['body' => 'Met the clerk; documents promised Friday.'])->assertRedirect();

        $this->assertSame(1, $inv->notes()->count());
        $this->signIn($lead)->get('/admin/investigations/'.$inv->id)->assertSee('Met the clerk');
        // No route edits or deletes a note.
        $this->signIn($lead)->put('/admin/investigations/'.$inv->id.'/notes', ['body' => 'changed'])->assertStatus(405);
        $this->signIn($lead)->delete('/admin/investigations/'.$inv->id.'/notes')->assertStatus(405);
        $this->assertTrue(AuditLog::query()->where('event', 'investigation.note_added')->exists());
    }
}
