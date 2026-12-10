<?php

namespace App\People;

use DateTimeImmutable;

/**
 * Made-up members for a test church: families with parents and children,
 * people living alone, members and non-members, in the usual departments.
 * Nobody here is a real person. The rows are in the layout of the members
 * template (MemberSheet), so they go in the same way a real list does.
 * The same number of households always gives the same people.
 */
class SampleMembers
{
    private const SURNAMES = ['Mushi', 'Kimaro', 'Massawe', 'Mwakalinga', 'Mrema', 'Kileo', 'Shirima', 'Lyimo', 'Minja', 'Temba',
        'Mollel', 'Laizer', 'Mwakyusa', 'Mwambene', 'Kayombo', 'Ngowi', 'Swai', 'Urio', 'Makundi', 'Chacha', 'Marwa', 'Nyerere',
        'Magesa', 'Bwire', 'Mabula', 'Masanja', 'Shija', 'Maganga', 'Kapinga', 'Komba', 'Haule', 'Mapunda', 'Sanga', 'Mbwambo',
        'Mgonja', 'Kisanga', 'Msuya', 'Mchome', 'Semboja', 'Kilonzo'];

    private const MEN = ['Daudi', 'Elia', 'Juma', 'Paulo', 'Petro', 'Yohana', 'Samweli', 'Emanueli', 'Baraka', 'Amani', 'Godfrey',
        'Joseph', 'Musa', 'Isaya', 'Danieli', 'Stephano', 'Filipo', 'Andrea', 'Yakobo', 'Benjamini', 'Ezekieli', 'Nuhu', 'Abeli',
        'Gideoni', 'Tumaini', 'Frank', 'Richard', 'Erasto', 'Zakaria', 'Mathayo', 'Timotheo', 'Tito', 'Lazaro', 'Nehemia', 'Obadia'];

    private const WOMEN = ['Grace', 'Neema', 'Rehema', 'Upendo', 'Furaha', 'Zawadi', 'Esther', 'Ruth', 'Maria', 'Martha', 'Sara',
        'Rebeka', 'Rahel', 'Debora', 'Naomi', 'Anna', 'Elizabeth', 'Joyce', 'Agnes', 'Happiness', 'Faraja', 'Imani', 'Tumaini',
        'Pendo', 'Witness', 'Glory', 'Rose', 'Janeth', 'Salome', 'Lidia', 'Prisila', 'Dorkasi', 'Eunike', 'Hana', 'Mariamu'];

    private const TODAY = '2026-12-01';

    private int $seed;

    private int $number = 0;

    private int $phone = 0;

    /** @var array<string, true> */
    private array $names = [];

    /** @var array<string, true> */
    private array $households = [];

    /** @return list<array<string, string>> rows keyed like MemberSheet::COLUMNS */
    public function rows(int $households = 60): array
    {
        $this->seed = 2027;
        $this->number = $this->phone = 0;
        $this->names = $this->households = [];
        $rows = [];

        for ($i = 0; $i < $households; $i++) {
            $kind = $this->roll(100);
            $surname = $this->pick(self::SURNAMES);

            if ($kind < 60) {
                array_push($rows, ...$this->family($surname, true));
            } elseif ($kind < 72) {
                array_push($rows, ...$this->family($surname, false));
            } elseif ($kind < 82) {
                // a widow or widower living alone
                $man = $this->roll(100) < 35;
                $person = $this->adult($surname, $man, 62 + $this->roll(22));
                $person['marital_status'] = 'widowed';
                $person['household'] = $this->household($surname, $person['first_name']);
                $person['household_role'] = 'head';
                $person['groups'] = $man ? 'Elders' : 'Dorcas';
                $rows[] = $person;
            } else {
                // a young adult on their own
                $man = $this->roll(100) < 50;
                $person = $this->adult($surname, $man, 20 + $this->roll(12));
                $person['marital_status'] = 'single';
                $person['groups'] = $this->roll(100) < 50 ? 'Youth (AY); Youth Choir' : 'Youth (AY)';
                $rows[] = $person;
            }
        }

        return $rows;
    }

    /** @return list<array<string, string>> */
    private function family(string $surname, bool $bothParents): array
    {
        $motherAge = 26 + $this->roll(34);
        $rows = [];
        $father = null;

        if ($bothParents) {
            $father = $this->adult($surname, true, $motherAge + 1 + $this->roll(8));
            $father['marital_status'] = 'married';
            $father['household_role'] = 'head';
            $father['groups'] = $this->pick(['Adventist Men', 'Adventist Men; Deacons', 'Elders', 'Church Choir', 'Adventist Men; Stewardship']);
        }

        // a few wives are not members: no number and no baptism, so the family tree still shows them
        $mother = $this->adult($surname, false, $motherAge, member: ! $bothParents || $this->roll(100) >= 8);
        $mother['maiden_name'] = $this->pick(array_values(array_diff(self::SURNAMES, [$surname])));
        $mother['marital_status'] = $bothParents ? 'married' : $this->pick(['widowed', 'single', 'divorced']);
        $mother['household_role'] = $bothParents ? 'spouse' : 'head';
        $mother['groups'] = $mother['standing'] === 'no' ? '' : $this->pick(['Dorcas', 'Dorcas; Deaconesses', 'Church Choir', 'Women\'s Ministries', 'Dorcas; Women\'s Ministries']);

        $household = $this->household($surname, ($father ?? $mother)['first_name']);
        $city = $this->pick(['Dar es Salaam', 'Dar es Salaam', 'Dar es Salaam', 'Kinondoni', 'Mikocheni']);

        if ($father) {
            $father['spouse'] = $this->ref($mother);
            $mother['spouse'] = $this->ref($father);
            $rows[] = $father + ['household' => $household, 'city' => $city];
        }
        $rows[] = $mother + ['household' => $household, 'city' => $city];

        $children = min(1 + $this->roll(4), max(1, intdiv($motherAge - 20, 3)));
        $age = min($motherAge - 19, 3 + $this->roll(24));

        for ($c = 0; $c < $children && $age >= 0; $c++) {
            $boy = $this->roll(100) < 50;
            $first = $this->unique($boy ? self::MEN : self::WOMEN, $surname);
            $baptized = $age >= 12 && $this->roll(100) < 75;

            $child = [
                'first_name' => $first, 'last_name' => $surname, 'gender' => $boy ? 'M' : 'F',
                'date_of_birth' => $this->born($age), 'standing' => $baptized ? 'yes' : 'no',
                'household' => $household, 'household_role' => 'child', 'city' => $city,
                'mother' => $this->ref($mother), 'father' => $father ? $this->ref($father) : '',
                'groups' => match (true) {
                    $age >= 16 => 'Youth (AY)'.($this->roll(100) < 40 ? '; Youth Choir' : ''),
                    $age >= 10 => 'Pathfinders',
                    $age >= 4 => 'Adventurers',
                    default => '',
                },
            ];

            if ($baptized) {
                $child['member_number'] = $this->memberNumber();
                $child['baptism_date'] = $this->born($age - 12 - $this->roll(max(1, min(4, $age - 11))));
            }
            if ($age >= 17) {
                $child['phone_mobile'] = $this->phoneNumber();
                $child['marital_status'] = 'single';
            }

            $rows[] = $child;
            $age -= 2 + $this->roll(3);
        }

        return $rows;
    }

    /** @return array<string, string> */
    private function adult(string $surname, bool $man, int $age, bool $member = true): array
    {
        $first = $this->unique($man ? self::MEN : self::WOMEN, $surname);

        $person = [
            'first_name' => $first, 'last_name' => $surname, 'gender' => $man ? 'M' : 'F',
            'date_of_birth' => $this->born($age), 'phone_mobile' => $this->phoneNumber(),
            'standing' => $member ? 'yes' : 'no',
        ];

        if ($member) {
            $person['member_number'] = $this->memberNumber();
            $person['baptism_date'] = $this->born($age - 13 - $this->roll(max(1, $age - 14)));
        }

        return $person;
    }

    /** How another row names this person: by member number, or by full name. */
    private function ref(array $person): string
    {
        return $person['member_number'] ?? "{$person['first_name']} {$person['last_name']}";
    }

    private function unique(array $firstNames, string $surname): string
    {
        for ($try = 0; $try < 200; $try++) {
            $first = $this->pick($firstNames);
            if (! isset($this->names["{$first} {$surname}"])) {
                $this->names["{$first} {$surname}"] = true;

                return $first;
            }
        }

        $first = $this->pick($firstNames).' '.chr(65 + count($this->names) % 26);
        $this->names["{$first} {$surname}"] = true;

        return $first;
    }

    private function household(string $surname, string $headFirstName): string
    {
        $name = "{$surname} family";
        if (isset($this->households[$name])) {
            $name = "{$surname} family ({$headFirstName})";
        }
        $this->households[$name] = true;

        return $name;
    }

    private function memberNumber(): string
    {
        return sprintf('MK-%04d', ++$this->number);
    }

    private function phoneNumber(): string
    {
        return sprintf('0%d %03d %03d', $this->pick([713, 754, 655, 784, 622]), 600 + intdiv(++$this->phone, 1000), $this->phone % 1000);
    }

    /** A birthday for someone of this age, as day/month/year the way the template asks. */
    private function born(int $yearsAgo): string
    {
        $date = (new DateTimeImmutable(self::TODAY))
            ->modify('-'.max(0, $yearsAgo).' years')
            ->modify('-'.$this->roll(360).' days');

        return $date->format('d/m/Y');
    }

    private function pick(array $from): mixed
    {
        return $from[$this->roll(count($from))];
    }

    /** A number from 0 to $below - 1, the same every run. */
    private function roll(int $below): int
    {
        $this->seed = ($this->seed * 1103515245 + 12345) & 0x7FFFFFFF;

        return intdiv($this->seed, 65536) % max(1, $below);
    }
}
