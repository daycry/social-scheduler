<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AccountEmailChanged;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

// Cambiar el correo da el control de la cuenta (permite restablecer la contraseña): exige confirmar la identidad y se avisa al anterior.

beforeEach(function () {
    Notification::fake();
    $this->user = User::factory()->create(['name' => 'Ana', 'email' => 'ana@example.com']);
    $this->data = fn (array $changes = []) => $changes + ['name' => 'Ana', 'email' => 'ana@example.com'];
});

test('con la sesión sola no se cambia el correo: se pide confirmar y se vuelve al perfil', function () {
    $this->actingAs($this->user)->from('/profile')->patch('/profile', ($this->data)(['name' => 'Otra', 'email' => 'ladron@example.com']))->assertRedirect(route('password.confirm'));
    $this->patchJson('/profile', ($this->data)(['email' => 'ladron@example.com']))->assertStatus(423);
    // Ni con otras mayúsculas o espacios, ni para saber qué correos están registrados.
    $taken = User::factory()->create(['email' => 'luis@example.com']);
    foreach (['ANA@example.com', $taken->email] as $email) {
        $this->from('/profile')->patch('/profile', ($this->data)(['email' => $email]))->assertRedirect(route('password.confirm'))->assertSessionHasNoErrors();
    }
    expect($this->user->fresh()->only(['name', 'email']))->toBe(['name' => 'Ana', 'email' => 'ana@example.com'])->and($this->user->fresh()->email_verified_at)->not->toBeNull();
    Notification::assertNothingSent();

    $this->post('/confirm-password', ['password' => 'password'])->assertRedirect(url('/profile'));
    $this->patch('/profile', ($this->data)(['email' => 'nueva@example.com']))->assertRedirect('/profile')->assertSessionHasNoErrors();
    expect($this->user->fresh()->email)->toBe('nueva@example.com')->and($this->user->fresh()->email_verified_at)->toBeNull();
});

test('una confirmación caducada no sirve para cambiar el correo', function () {
    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
    $this->travel(config('auth.password_timeout') + 1)->seconds();
    $this->from('/profile')->patch('/profile', ($this->data)(['email' => 'nueva@example.com']))->assertRedirect(route('password.confirm'));
    expect($this->user->fresh()->email)->toBe('ana@example.com');
});

test('cambiar el nombre o los avisos sigue sin pedir nada ni avisar', function () {
    $this->actingAs($this->user)->patch('/profile', ($this->data)(['name' => 'Ana María', 'email' => ' ana@example.com ', 'notify_by_mail' => true]))->assertRedirect('/profile')->assertSessionHasNoErrors();
    expect($this->user->fresh()->name)->toBe('Ana María')->and($this->user->fresh()->email_verified_at)->not->toBeNull();
    Notification::assertNothingSent();
});

test('el correo anterior recibe un aviso, sin la dirección nueva, y queda en la auditoría', function () {
    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()])->patch('/profile', ($this->data)(['email' => 'nueva@example.com']))->assertSessionHasNoErrors();

    Notification::assertSentOnDemandTimes(AccountEmailChanged::class, 1);
    Notification::assertSentOnDemand(AccountEmailChanged::class, function (AccountEmailChanged $notice, array $channels, AnonymousNotifiable $to) {
        $mail = $notice->toMail($to);
        $text = implode(' ', [$mail->subject, ...$mail->introLines, ...$mail->outroLines]);
        expect($channels)->toBe(['mail'])->and($to->routes)->toBe(['mail' => 'ana@example.com'])->and($notice->queue)->toBe(config('queue.map.notifications'))
            ->and($text)->toContain('correo')->toContain('127.0.0.x')->toContain(config('legal.contact_email'))->not->toContain('nueva@example.com');

        return true;
    });
    $row = AuditLog::where('action', 'auth.email.changed')->sole();
    expect($row->user_id)->toBe($this->user->id)->and(json_encode($row))->not->toContain('@example.com');
});

test('el perfil lleva a confirmar y vuelve al campo del correo', function () {
    $this->actingAs($this->user)->get('/profile/email')->assertRedirect(route('password.confirm'));
    $this->post('/confirm-password', ['password' => 'password'])->assertRedirect(url('/profile/email'));
    $this->get('/profile/email')->assertRedirect(route('profile.edit', ['email' => 'change']));
    $this->get('/profile')->assertInertia(fn (Assert $page) => $page->where('passkeys.confirmed', true));
});

test('solo se avisa a una dirección que era suya, y el cambio de correo tiene tope', function () {
    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
    $this->patch('/profile', ($this->data)(['email' => 'ajena@example.org']))->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(AccountEmailChanged::class, 1);

    // `ajena@example.org` nunca se verificó: quien la escribió por error, o a propósito, no puede llenarle el buzón.
    foreach (range(2, config('rate_limits.email_change')) as $turn) {
        $this->patch('/profile', ($this->data)(['email' => $turn % 2 === 0 ? 'ana@example.com' : 'ajena@example.org']))->assertSessionHasNoErrors();
    }
    Notification::assertSentOnDemandTimes(AccountEmailChanged::class, 1);

    $email = $this->user->fresh()->email;
    $this->patch('/profile', ($this->data)(['email' => 'otra@example.org']))->assertStatus(429);
    expect($this->user->fresh()->email)->toBe($email);
    $this->patch('/profile', ($this->data)(['name' => 'Ana María', 'email' => $email]))->assertSessionHasNoErrors();
});
