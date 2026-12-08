<?php

namespace Tests\Feature;

use App\Enums\PartyKind;
use App\Models\Book;
use App\Models\PlateJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Plate jobs: the processor and the book are typed or picked (plates are made before the work order), the plate
 * size is kept, and plates come back in parts, each return saved with its date.
 */
class PlateReturnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_typed_processor_and_size_are_saved_and_the_book_is_written_when_plates_come_back(): void
    {
        $owner = User::factory()->owner()->create();
        Book::factory()->create(['name' => 'Urdu Qaida']);

        // Giving plates asks no book: it is not known yet.
        $this->actingAs($owner)->get(route('plate-jobs.create'))->assertOk()
            ->assertSee('name="processor_name"', false)->assertDontSee('name="book_name"', false)->assertDontSee('Choose processor');
        $this->actingAs($owner)->post(route('plate-jobs.store'), [
            'processor_name' => '  Ali  Plates ', 'plate_size' => '20 × 30', 'plates' => 12, 'rate' => 350, 'job_on' => today()->subDays(3)->toDateString(),
        ])->assertSessionHasNoErrors();

        $job = PlateJob::query()->sole();
        $this->assertSame('Ali Plates', $job->processor->name);
        $this->assertSame(PartyKind::PlateProcessor, $job->processor->kind);
        $this->assertNull($job->book_name);
        $this->assertSame('20 × 30', $job->plate_size);

        // The Plates returned form asks the book, typed or picked; a known book is spelled as on the Books list.
        $this->actingAs($owner)->get(route('plate-jobs.index'))->assertOk()->assertSee('name="book_name"', false)->assertSee('<option value="Urdu Qaida">', false);
        $group = $job->party_id.'|20 × 30';
        $this->actingAs($owner)->post(route('plate-jobs.returns.store'), ['group' => $group, 'returned_plates' => 8, 'returned_on' => today()->toDateString(), 'book_name' => 'urdu qaida'])
            ->assertSessionHasNoErrors();
        // Some of the same plates came back for another book, not on the list yet: kept as typed and offered next time.
        $this->actingAs($owner)->patch(route('plate-jobs.return', $job), ['returned_plates' => 3, 'returned_on' => today()->toDateString(), 'book_name' => 'Islamiat Class 3'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Urdu Qaida' => 8, 'Islamiat Class 3' => 3], $job->fresh()->returnedBooks());
        // The row shows each book with its plates.
        $this->actingAs($owner)->get(route('plate-jobs.index', ['show' => 'all']))->assertSee('Urdu Qaida')->assertSee('8 plates')->assertSee('Islamiat Class 3')->assertSee('3 plates');
        $this->actingAs($owner)->get(route('plate-jobs.edit', $job))->assertSee('<option value="Islamiat Class 3">', false);
        $this->actingAs($owner)->get(route('plate-jobs.create'))->assertSee('<option value="Ali Plates">', false)->assertSee('<option value="20 × 30">', false);

        // Editing the job keeps the plates' books.
        $this->actingAs($owner)->put(route('plate-jobs.update', $job), [
            'processor_name' => 'Ali Plates', 'plate_size' => '20 × 30', 'plates' => 12, 'rate' => 360, 'job_on' => today()->subDays(3)->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame(['Urdu Qaida' => 8, 'Islamiat Class 3' => 3], $job->fresh()->returnedBooks());
    }

    public function test_plates_come_back_in_parts_each_with_its_date(): void
    {
        $owner = User::factory()->owner()->create();
        $job = PlateJob::factory()->create(['plates' => 12, 'job_on' => today()->subDays(10)]);

        $this->actingAs($owner)->patch(route('plate-jobs.return', $job), ['returned_plates' => 5, 'returned_on' => today()->subDays(4)->toDateString()])->assertSessionHasNoErrors();
        $this->actingAs($owner)->patch(route('plate-jobs.return', $job), ['returned_plates' => 4, 'returned_on' => today()->toDateString()])->assertSessionHasNoErrors();
        // No more can come back than are still with the processor.
        $this->actingAs($owner)->patch(route('plate-jobs.return', $job), ['returned_plates' => 4, 'returned_on' => today()->toDateString()])->assertSessionHasErrors('returned_plates');

        $job->refresh();
        $this->assertSame(9, $job->returned_plates);
        $this->assertSame(3, $job->platesHeld());
        $this->assertSame([5, 4], $job->returns->pluck('plates')->all());
        // The row shows the totals; its record page lists each return with its date.
        $this->actingAs($owner)->get(route('plate-jobs.index', ['show' => 'all']))->assertSeeInOrder(['12', '9', '3']);
        $this->actingAs($owner)->get(route('records.show', ['plate-job', $job->id]))->assertOk()->assertSeeInOrder([today()->subDays(4)->format('j M Y'), '5', today()->format('j M Y'), '4']);

        // Deleting a return puts those plates back with the processor.
        $this->actingAs($owner)->from(route('plate-jobs.edit', $job))->delete(route('records.destroy', ['plate-return', $job->returns->first()->id]))->assertSessionHasNoErrors();
        $this->assertSame(4, $job->fresh()->returned_plates);
    }
}
