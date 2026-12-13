<?php

namespace App\Livewire\Concerns;

use App\Conference\Conferences;
use Livewire\Attributes\Url;

/**
 * The conference a conference screen is for, kept in the address. A user of
 * one conference never chooses; a user of several gets a list. The database
 * (part 43) checks again on every report that the user belongs to it.
 */
trait PicksConference
{
    #[Url]
    public string $org = '';

    /** @var ?array the conference, its day, currency and churches (conference_frame) */
    private ?array $conference = null;

    /** @return array<string, object> */
    protected function conferences(): array
    {
        return app(Conferences::class)->mine();
    }

    protected function settleConference(): void
    {
        $mine = $this->conferences();
        abort_if($mine === [], 403);

        if (! isset($mine[$this->org])) {
            $this->org = (string) array_key_first($mine);
            $this->conference = null;
        }
    }

    public function updatedOrg(): void
    {
        $this->conference = null;
        $this->settleConference();
    }

    protected function conference(): array
    {
        $this->settleConference();

        if ($this->conference === null || $this->conference['organization_id'] !== $this->org) {
            $this->conference = app(Conferences::class)->frame($this->org);
        }

        return $this->conference;
    }

    /** @return array<string, string> id => name, for the list */
    protected function conferenceChoices(): array
    {
        return array_map(fn ($o) => $o->name, $this->conferences());
    }
}
