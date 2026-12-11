<?php

namespace Tests\Feature\Firm;

use App\Actions\Fortify\CreateNewUser;
use App\Notifications\FirmRegisteredNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Nowa firma w portalu - e-mail z kolejki do zespołu Work4you (m.koziol@work4you.global),
 * wysyłany przy pierwszym uzupełnieniu NIP w profilu, nie przy samej rejestracji.
 */
class FirmRegisteredNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['firm', 'recruit', 'worker', 'admin'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        config(['premium.welcome_points' => 0, 'services.crm.url' => null]);
    }

    private function register(string $type, string $email)
    {
        return app(CreateNewUser::class)->create([
            'name' => 'Nowa Firma',
            'type' => $type,
            'email' => $email,
            'password' => 'Haslo123!Haslo',
            'password_confirmation' => 'Haslo123!Haslo',
            'terms' => true,
        ]);
    }

    private function profilePayload(string $nip): array
    {
        return [
            'nip' => $nip,
            'regon' => '123456789',
            'description' => 'Opis firmy',
            'street' => 'Prosta',
            'number' => '1',
            'city' => 'Warszawa',
            'postal' => '00-001',
            'countryJson' => ['name' => 'Polska'],
            'contact_phone' => [['phone' => '500600700', 'desc' => 'Biuro']],
            'invoice_same' => true,
        ];
    }

    public function test_registration_alone_does_not_send_firm_email(): void
    {
        Notification::fake();

        $this->register('firm', 'nowa@firma.pl');

        Notification::assertSentOnDemandTimes(FirmRegisteredNotification::class, 0);
    }

    public function test_marta_gets_email_when_firm_fills_nip_for_the_first_time(): void
    {
        Notification::fake();

        $firm = $this->register('firm', 'nowa@firma.pl');
        $firm->forceFill(['email_verified_at' => now()])->save();

        $this->actingAs($firm)
            ->put(route('firm.update.form'), $this->profilePayload('5260250274'))
            ->assertSessionHasNoErrors();

        Notification::assertSentOnDemandTimes(FirmRegisteredNotification::class, 1);
        Notification::assertSentOnDemand(FirmRegisteredNotification::class, function ($notification, $channels, AnonymousNotifiable $notifiable) use ($firm) {
            $mail = $notification->toMail($notifiable);

            return $notifiable->routes['mail'] === ['m.koziol@work4you.global']
                && $notification->firm->is($firm)
                && str_contains($mail->subject, 'Nowa Firma')
                && in_array('E-mail: nowa@firma.pl', $mail->introLines)
                && in_array('NIP: 5260250274', $mail->introLines)
                && $mail->actionUrl === null;
        });
        $this->assertContains(\Illuminate\Contracts\Queue\ShouldQueue::class, class_implements(FirmRegisteredNotification::class));
    }

    public function test_changing_already_filled_nip_does_not_send_email_again(): void
    {
        $firm = $this->register('firm', 'nowa@firma.pl');
        $firm->forceFill(['email_verified_at' => now()])->save();
        $firm->firm->update(['nip' => '5260250274']);

        Notification::fake();

        $this->actingAs($firm)
            ->put(route('firm.update.form'), $this->profilePayload('7010012345'))
            ->assertSessionHasNoErrors();

        $this->assertSame('7010012345', $firm->firm->fresh()->nip);
        Notification::assertSentOnDemandTimes(FirmRegisteredNotification::class, 0);
    }

    public function test_worker_registration_does_not_send_firm_email(): void
    {
        Notification::fake();

        $this->register('worker', 'pracownik@example.com');

        Notification::assertNotSentTo(new AnonymousNotifiable, FirmRegisteredNotification::class);
        Notification::assertSentOnDemandTimes(FirmRegisteredNotification::class, 0);
    }
}
