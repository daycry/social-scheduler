<?php

use App\Connectors\Network;
use App\Jobs\GenerateReport;
use App\Models\AccountSnapshot;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Report;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow('2026-11-01 12:00:00');
    Storage::fake('local');
    config(['filesystems.media' => 'local']);
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create(['name' => 'Marca A']);
});

function readyReport(User $user, Brand $brand, string $format = 'csv'): Report
{
    $r = Report::factory()->create(['user_id' => $user->id, 'brand_id' => $brand->id, 'format' => $format, 'status' => 'ready', 'path' => "reports/{$user->id}/x.{$format}", 'size' => 10]);
    Storage::disk('local')->put($r->path, $format === 'pdf' ? '%PDF-1.4 test' : 'a,b');

    return $r;
}

it('Reports: genera en cola reports con timeout < 120 (PDF y CSV)', function () {
    Bus::fake();

    $this->actingAs($this->user)->post(route('reports.store'), [
        'brand_id' => $this->brand->uuid, 'from' => '2026-10-01', 'to' => '2026-10-31', 'compare' => 'previous', 'formats' => ['pdf', 'csv'],
    ])->assertRedirect(route('reports.index', ['brand_id' => $this->brand->uuid]));

    Bus::assertDispatched(GenerateReport::class, 2);
    expect(Report::count())->toBe(2)->and((new GenerateReport(1))->queue)->toBe('reports')->and((new GenerateReport(1))->timeout)->toBeLessThan(120);
});

it('Reports: el job genera el fichero (sync) y la lista ofrece descarga firmada', function () {
    $this->actingAs($this->user)->post(route('reports.store'), [
        'brand_id' => $this->brand->uuid, 'from' => '2026-10-01', 'to' => '2026-10-31', 'formats' => ['csv'],
    ]);

    $this->actingAs($this->user)->get(route('reports.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Reports/Index')
            ->has('reports', 1, fn (Assert $row) => $row
                ->where('brand', 'Marca A')
                ->where('status', 'ready')
                ->where('format', 'csv')
                ->hasAll(['id', 'from', 'to', 'compare', 'size', 'error', 'created_at', 'download_url', 'deletable']))
            ->where('reports.0.download_url', fn ($u) => str_contains($u, '/link')));
});

it('Reports: valida rango y formatos', function () {
    $this->actingAs($this->user)->post(route('reports.store'), ['brand_id' => $this->brand->uuid, 'from' => '2026-10-31', 'to' => '2026-10-01', 'formats' => ['csv']])->assertSessionHasErrors('from');
    $this->actingAs($this->user)->post(route('reports.store'), ['brand_id' => $this->brand->uuid, 'from' => '2026-10-01', 'to' => '2026-10-31', 'formats' => ['exe']])->assertSessionHasErrors('formats.0');
});

it('Reports: descarga solo con firma valida (sin sesion); caducada o alterada = 403', function () {
    $report = readyReport($this->user, $this->brand, 'pdf');

    $this->get("/reports/{$report->uuid}/download/{$this->user->uuid}")->assertForbidden(); // sin firma

    $url = $report->signedDownloadUrl();
    expect($url)->toContain('signature=')->toContain("reports/{$report->uuid}/download/{$this->user->uuid}");
    $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf')
        ->assertDownload('informe-marca-a-2026-10-01_2026-10-30.pdf'); // anonimo: no hace falta sesion

    $this->get(str_replace("/{$this->user->uuid}?", '/'.Str::uuid7().'?', $url))->assertForbidden(); // dueno alterado
    $this->get(str_replace("reports/{$report->uuid}/", 'reports/'.Str::uuid7().'/', $url))->assertForbidden(); // id alterado

    $this->travel(6)->minutes();
    $this->get($url)->assertForbidden(); // caducado (TTL 5 min)
    $this->travelBack();
});

it('Reports: la descarga solo sirve informes ready y del dueno firmado, y queda auditada', function () {
    $report = readyReport($this->user, $this->brand);
    $other = User::factory()->create();

    // Firma valida pero atada a OTRO usuario: no sirve el informe ajeno.
    $forged = URL::temporarySignedRoute('reports.download', now()->addMinutes(5), ['report' => $report->uuid, 'owner' => $other->uuid]);
    $this->get($forged)->assertNotFound();
    expect(AuditLog::where('action', 'report_download')->count())->toBe(0);

    $this->get($report->signedDownloadUrl())->assertOk();
    $log = AuditLog::where('action', 'report_download')->sole();
    expect($log->user_id)->toBe($this->user->id)->and($log->outcome)->toBe('ok')->and($log->resource_id)->toBe($report->id);

    $report->update(['status' => 'processing']);
    $this->get($report->signedDownloadUrl())->assertNotFound(); // no ready
});

it('Reports: Descargar genera un enlace firmado nuevo (el de pantalla no caduca)', function () {
    $report = readyReport($this->user, $this->brand);

    $res = $this->actingAs($this->user)->get(route('reports.link', $report));
    $res->assertRedirect();
    expect($res->headers->get('Location'))->toContain('signature=')->toContain("reports/{$report->uuid}/download/{$this->user->uuid}");

    $other = User::factory()->create();
    $this->actingAs($other)->get(route('reports.link', $report))->assertNotFound();
});

it('Reports: aislamiento, otro usuario no ve ni borra un informe ajeno ni genera de marca ajena', function () {
    $report = readyReport($this->user, $this->brand);
    $other = User::factory()->create();

    $this->actingAs($other)->get(route('reports.index'))->assertInertia(fn (Assert $p) => $p->component('Reports/Index')
        ->has('reports', 0)
        ->has('brands', 0)
        ->where('pagination.has_more', false)
        ->where('pagination.next_cursor', null)
        ->where('pagination.total', 0)
        ->where('defaults.brand_id', null)
        ->hasAll(['defaults.from', 'defaults.to', 'defaults.compare']));
    $this->actingAs($other)->delete(route('reports.destroy', $report))->assertNotFound();
    expect(Report::withoutUserScope()->count())->toBe(1);

    Bus::fake();
    $this->actingAs($other)->post(route('reports.store'), ['brand_id' => $this->brand->uuid, 'from' => '2026-10-01', 'to' => '2026-10-31', 'formats' => ['csv']])->assertNotFound();
    Bus::assertNotDispatched(GenerateReport::class);
});

it('Reports: limita los informes en curso', function () {
    Bus::fake();
    Report::factory()->count(5)->create(['user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'status' => 'pending']);

    $this->actingAs($this->user)->post(route('reports.store'), ['brand_id' => $this->brand->uuid, 'from' => '2026-10-01', 'to' => '2026-10-31', 'formats' => ['csv']])
        ->assertSessionHasErrors('formats');
});

test('generated reports record the social accounts included by their blocks', function () {
    $mine = SocialAccount::factory()->for($this->brand)->network(Network::YouTube)->create();
    SocialAccount::factory()->for($this->brand)->create(['status' => 'desconectada']);
    SocialAccount::factory()->for($this->brand)->network(Network::YouTube)->create();
    AccountSnapshot::withoutUserScope()->create(['user_id' => $mine->user_id, 'brand_id' => $mine->brand_id,
        'social_account_id' => $mine->id, 'network' => 'youtube', 'date' => '2026-10-19', 'metrics' => ['views' => 42]]);
    $base = ['brand_id' => $this->brand->uuid, 'from' => '2026-10-01', 'to' => '2026-10-31'];
    $this->actingAs($this->user)->post(route('reports.store'), $base + ['formats' => ['csv']])->assertSessionHasNoErrors();
    $this->post(route('reports.store'), $base + ['formats' => ['pdf'], 'blocks' => [['type' => 'text', 'text' => 'Nota']]])->assertSessionHasNoErrors();
    expect(Report::first()->source_account_ids)->toBe([$mine->id])
        ->and(Report::latest('id')->first()->source_account_ids)->toBe([]);
});
