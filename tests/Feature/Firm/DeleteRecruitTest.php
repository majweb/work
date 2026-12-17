<?php

namespace Tests\Feature\Firm;

use App\Models\Aplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesProjects;
use Tests\TestCase;

/**
 * Firma nie może usunąć rekrutera, który ma powiązane dane (ogłoszenia, aplikacje itd.):
 * usunięcie wywalało się na kluczach obcych (błąd 1451) albo kasowałoby kaskadowo aplikacje firmy.
 * Dostaje komunikat, a rekruter i jego dane zostają.
 */
class DeleteRecruitTest extends TestCase
{
    use CreatesProjects;
    use RefreshDatabase;

    private User $firm;

    private User $recruit;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['firm', 'recruit', 'worker'] as $role) {
            Role::firstOrCreate(['name' => $role]);
        }

        $this->firm = User::factory()->create();
        $this->firm->assignRole('firm');
        $this->recruit = User::factory()->create(['recruiter_from_firm_id' => $this->firm->id]);
        $this->recruit->assignRole('recruit');
    }

    private function aplication(array $attributes): Aplication
    {
        $worker = User::factory()->create();
        $project = $this->createProject($this->firm);

        return Aplication::forceCreate($attributes + [
            'user_id' => $this->firm->id,
            'recruiter_id' => $this->firm->id,
            'aplication_user_id' => $worker->id,
            'project_id' => $project->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertBlocked(): void
    {
        $this->actingAs($this->firm)
            ->from(route('recruits.index'))
            ->delete(route('recruits.destroy', $this->recruit))
            ->assertRedirect(route('recruits.index'))
            ->assertSessionHas('flash.banner', __('translate.deleteRecruitBlocked'))
            ->assertSessionHas('flash.bannerStyle', 'danger');

        $this->assertNotNull(User::find($this->recruit->id));
    }

    public function test_recruit_assigned_to_project_cannot_be_deleted(): void
    {
        $project = $this->createProject($this->firm, ['recruiter_id' => $this->recruit->id]);

        $this->assertBlocked();
        $this->assertSame($this->recruit->id, (int) $project->fresh()->recruiter_id);
    }

    public function test_recruit_who_opened_application_cannot_be_deleted(): void
    {
        $aplication = $this->aplication(['opened_by_user_id' => $this->recruit->id]);

        $this->assertBlocked();
        $this->assertSame($this->recruit->id, (int) $aplication->fresh()->opened_by_user_id);
    }

    public function test_recruit_with_own_applications_cannot_be_deleted_so_they_are_not_cascaded(): void
    {
        $aplication = $this->aplication(['recruiter_id' => $this->recruit->id]);

        $this->assertBlocked();
        $this->assertNotNull($aplication->fresh());
    }

    public function test_recruit_without_linked_data_is_deleted(): void
    {
        $this->actingAs($this->firm)
            ->delete(route('recruits.destroy', $this->recruit))
            ->assertRedirect(route('recruits.index'))
            ->assertSessionHas('flash.banner', __('translate.deleteRecruit'))
            ->assertSessionHas('flash.bannerStyle', 'success');

        $this->assertNull(User::find($this->recruit->id));
    }
}
