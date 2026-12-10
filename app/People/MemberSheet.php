<?php

namespace App\People;

use App\Support\Phone;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * The members spreadsheet: one template for every church.
 *
 * One row is one person. Families are made with three kinds of column: the
 * household a person belongs to, their father, mother and husband or wife
 * (each named by member number or by full name as written in the sheet), and
 * the groups they are in.
 *
 * check() reads the rows against the church's records and says what would be
 * loaded and what is wrong; load() writes it, as the signed-in user, through
 * the same tables the screens use, so every rule of the database applies.
 * Nothing is loaded unless every row is right.
 */
class MemberSheet
{
    public const MAX_ROWS = 5000;

    /** key => [heading, what to put in it] */
    public const COLUMNS = [
        'member_number' => ['Member number', 'The church\'s roll or envelope number, if it uses one'],
        'title' => ['Title', 'Mr, Mrs, Dr, Pastor, Elder'],
        'first_name' => ['First name', 'Needed'],
        'middle_name' => ['Middle name', ''],
        'last_name' => ['Last name', 'Needed'],
        'maiden_name' => ['Maiden name', ''],
        'preferred_name' => ['Preferred name', 'The name they are known by, if different'],
        'gender' => ['Gender', 'M or F'],
        'date_of_birth' => ['Date of birth', 'Day/month/year, such as 14/03/1985'],
        'marital_status' => ['Marital status', 'single, married, widowed, divorced or separated'],
        'standing' => ['Member', 'yes for a member on the church\'s roll; no for a child, visitor or attender. Empty means yes'],
        'baptism_date' => ['Baptism date', 'Day/month/year, if known'],
        'phone_mobile' => ['Mobile phone', 'Receipt messages go to this number'],
        'phone_alt' => ['Other phone', ''],
        'email' => ['Email', ''],
        'address' => ['Address', ''],
        'city' => ['City or town', ''],
        'region' => ['Region', ''],
        'occupation' => ['Occupation', ''],
        'household' => ['Household', 'The same name on every person of one household, such as Mushi family'],
        'household_role' => ['Place in household', 'head, spouse, child, relative or other'],
        'father' => ['Father', 'His member number, or his full name as written in this sheet'],
        'mother' => ['Mother', 'Her member number, or her full name as written in this sheet'],
        'spouse' => ['Husband or wife', 'Member number, or full name as written in this sheet'],
        'groups' => ['Groups', 'Departments, classes and choirs, separated by ; such as Choir; Dorcas'],
        'notes' => ['Notes', ''],
    ];

    private const GENDER = ['m' => 'male', 'male' => 'male', 'me' => 'male', 'mume' => 'male', 'mwanaume' => 'male',
        'f' => 'female', 'female' => 'female', 'ke' => 'female', 'mke' => 'female', 'mwanamke' => 'female'];

    private const MARITAL = ['single' => 'single', 'married' => 'married', 'widowed' => 'widowed', 'widow' => 'widowed',
        'widower' => 'widowed', 'divorced' => 'divorced', 'separated' => 'separated'];

    private const YES_NO = ['yes' => true, 'y' => true, 'ndiyo' => true, 'member' => true, '1' => true, 'true' => true,
        'no' => false, 'n' => false, 'hapana' => false, 'non-member' => false, 'not a member' => false, '0' => false, 'false' => false];

    private const HOUSEHOLD_ROLE = ['head' => 'head', 'spouse' => 'spouse', 'wife' => 'spouse', 'husband' => 'spouse',
        'child' => 'child', 'son' => 'child', 'daughter' => 'child', 'relative' => 'relative', 'other' => 'other'];

    public function __construct(private ConnectionInterface $db, private string $churchId) {}

    // ---- the file -------------------------------------------------------------

    /** Write the template (headings, a line of guidance) with optional rows keyed like COLUMNS. */
    public static function write(string $path, array $rows = [], bool $withGuidance = true): void
    {
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(array_column(self::COLUMNS, 0)));

        if ($withGuidance) {
            $guidance = array_column(self::COLUMNS, 1);
            $guidance[0] = 'HOW TO FILL IN (delete this row or leave it): '.$guidance[0];
            $writer->addRow(Row::fromValues($guidance));
        }

        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(array_map(fn ($key) => (string) ($row[$key] ?? ''), array_keys(self::COLUMNS))));
        }

        $writer->close();
    }

    /**
     * Read a .xlsx or .csv file into rows keyed like COLUMNS.
     *
     * @return array{rows: list<array{line: int, values: array<string, string>}>, problems: list<string>}
     */
    public static function read(string $path, string $extension): array
    {
        $reader = strtolower($extension) === 'csv' ? new CsvReader : new XlsxReader;
        $reader->open($path);

        $rows = [];
        $problems = [];
        $map = null;

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $line => $row) {
                    $cells = array_map(self::text(...), $row->toArray());

                    if ($map === null) {
                        if (implode('', $cells) === '') {
                            continue;
                        }
                        [$map, $unknown] = self::headings($cells);
                        if (! isset($map['first_name'], $map['last_name'])) {
                            return ['rows' => [], 'problems' => [__('The first row must hold the template\'s headings, with at least "First name" and "Last name". Download the template and copy the members into it.')]];
                        }
                        foreach ($unknown as $heading) {
                            $problems[] = __('The column ":heading" is not in the template and was left out.', ['heading' => $heading]);
                        }

                        continue;
                    }

                    $values = [];
                    foreach ($map as $key => $index) {
                        $values[$key] = $cells[$index] ?? '';
                    }

                    if (implode('', $values) === '' || str_contains(implode(' ', array_slice($cells, 0, 3)), 'HOW TO FILL IN')) {
                        continue;
                    }

                    $rows[] = ['line' => $line, 'values' => $values + array_fill_keys(array_keys(self::COLUMNS), '')];

                    if (count($rows) > self::MAX_ROWS) {
                        return ['rows' => [], 'problems' => [__('The sheet has more than :count people. Load it in parts.', ['count' => number_format(self::MAX_ROWS)])]];
                    }
                }

                break;      // the first sheet only
            }
        } finally {
            $reader->close();
        }

        if ($map === null) {
            $problems[] = __('The file is empty.');
        }

        return ['rows' => $rows, 'problems' => $problems];
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_bool($value) => $value ? 'yes' : 'no',
            is_float($value) && floor($value) === $value => (string) (int) $value,
            default => trim(preg_replace('/\s+/u', ' ', (string) $value)),
        };
    }

    /** @return array{0: array<string, int>, 1: list<string>} column key => position, and headings not known */
    private static function headings(array $cells): array
    {
        $known = [];
        foreach (self::COLUMNS as $key => [$heading]) {
            $known[self::key($heading)] = $key;
            $known[self::key($key)] = $key;
        }
        $known += ['surname' => 'last_name', 'phone' => 'phone_mobile', 'mobile' => 'phone_mobile', 'sex' => 'gender',
            'dob' => 'date_of_birth', 'membernumber' => 'member_number', 'memberno' => 'member_number', 'spouse' => 'spouse',
            'standing' => 'standing', 'baptised' => 'baptism_date', 'baptized' => 'baptism_date', 'town' => 'city'];

        $map = $unknown = [];
        foreach ($cells as $index => $heading) {
            if ($heading === '') {
                continue;
            }
            $key = $known[self::key($heading)] ?? null;
            if ($key === null) {
                $unknown[] = $heading;
            } elseif (! isset($map[$key])) {
                $map[$key] = $index;
            }
        }

        return [$map, $unknown];
    }

    private static function key(string $text): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower($text));
    }

    // ---- checking ---------------------------------------------------------------

    /**
     * @param  list<array{line: int, values: array<string, string>}>  $rows
     * @return array{people: list<array>, errors: list<array{line: int, message: string}>, warnings: list<array{line: int, message: string}>,
     *               skipped: int, new_households: list<string>, new_groups: list<string>, links: int}
     */
    public function check(array $rows): array
    {
        $country = $this->db->table('churches')->where('id', $this->churchId)->value('country_code') ?: 'TZ';
        $today = (string) $this->db->scalar('select church_today(?)', [$this->churchId]);

        $existing = $this->db->table('people')->get(['id', 'member_number', 'first_name', 'middle_name', 'last_name', 'date_of_birth', 'phone_digits']);
        $byNumber = $byName = [];
        foreach ($existing as $person) {
            if ($person->member_number !== null) {
                $byNumber[mb_strtolower($person->member_number)] = $person;
            }
            foreach (array_unique([self::nameKey($person->first_name, $person->middle_name, $person->last_name),
                self::nameKey($person->first_name, '', $person->last_name)]) as $name) {
                $byName[$name][] = $person;
            }
        }
        $households = $this->db->table('households')->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id])->all();
        $groups = $this->db->table('groups')->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id])->all();

        $errors = $warnings = $people = [];
        $sheetNumbers = $sheetNames = [];
        $skipped = 0;

        // 1. each row on its own
        foreach ($rows as $row) {
            $v = $row['values'];
            $line = $row['line'];
            $fail = function (string $message) use (&$errors, $line) {
                $errors[] = ['line' => $line, 'message' => $message];
            };

            $p = ['line' => $line, 'skip' => false, 'existing_id' => null];

            foreach (['member_number', 'title', 'first_name', 'middle_name', 'last_name', 'maiden_name', 'preferred_name',
                'city', 'region', 'occupation', 'notes'] as $key) {
                $p[$key] = $v[$key] === '' ? null : $v[$key];
            }
            $p['address_line1'] = $v['address'] === '' ? null : $v['address'];

            if ($p['first_name'] === null || $p['last_name'] === null) {
                $fail(__('The first name and the last name are both needed.'));
            }

            $p['gender'] = $this->pick($v['gender'], self::GENDER, __('gender (M or F)'), $fail);
            $p['marital_status'] = $this->pick($v['marital_status'], self::MARITAL, __('marital status'), $fail);
            $isMember = $this->pick($v['standing'], self::YES_NO, __('"Member" column (yes or no)'), $fail);
            $p['membership_status'] = $isMember === false ? 'non_member' : 'member';
            $p['household_role'] = $this->pick($v['household_role'], self::HOUSEHOLD_ROLE, __('place in household'), $fail) ?? 'other';

            $p['date_of_birth'] = $this->date($v['date_of_birth'], __('date of birth'), $today, $fail);
            $p['baptism_date'] = $this->date($v['baptism_date'], __('baptism date'), $today, $fail);
            if ($p['date_of_birth'] && $p['baptism_date'] && $p['baptism_date'] < $p['date_of_birth']) {
                $fail(__('The baptism date is before the date of birth.'));
            }
            if ($p['baptism_date'] && $isMember === false) {
                $fail(__('A baptism date is given but the "Member" column says no.'));
            }

            $p['phone_mobile'] = Phone::normalize($v['phone_mobile'], $country);
            $p['phone_alt'] = Phone::normalize($v['phone_alt'], $country);
            foreach (['phone_mobile' => __('mobile phone'), 'phone_alt' => __('other phone')] as $key => $label) {
                if ($p[$key] !== null && ! preg_match('/^\+\d{9,15}$/', $p[$key])) {
                    $fail(__('The :what ":value" is not a phone number.', ['what' => __($label), 'value' => $v[$key]]));
                }
            }
            $p['email'] = $v['email'] === '' ? null : $v['email'];
            if ($p['email'] !== null && ! filter_var($p['email'], FILTER_VALIDATE_EMAIL)) {
                $fail(__('The email ":value" is not an email address.', ['value' => $p['email']]));
            }

            $p['household'] = $v['household'] === '' ? null : $v['household'];
            $p['groups'] = array_values(array_unique(array_filter(array_map('trim', preg_split('/[;\n]+/', $v['groups'])))));
            $p['refs'] = ['father' => $v['father'], 'mother' => $v['mother'], 'spouse' => $v['spouse']];

            // already on record?
            if ($p['member_number'] !== null) {
                $number = mb_strtolower($p['member_number']);
                if (isset($sheetNumbers[$number])) {
                    $fail(__('Member number :number is also on row :row.', ['number' => $p['member_number'], 'row' => $sheetNumbers[$number]]));
                }
                $sheetNumbers[$number] = $line;

                if (isset($byNumber[$number])) {
                    $there = $byNumber[$number];
                    if (mb_strtolower((string) $there->last_name) === mb_strtolower((string) $p['last_name'])) {
                        $p['skip'] = true;
                        $p['existing_id'] = $there->id;
                    } else {
                        $fail(__('Member number :number already belongs to :name.', ['number' => $p['member_number'], 'name' => $there->first_name.' '.$there->last_name]));
                    }
                }
            } elseif ($p['first_name'] !== null && $p['last_name'] !== null) {
                foreach ($byName[self::nameKey($p['first_name'], $p['middle_name'], $p['last_name'])] ?? [] as $there) {
                    $sameBirth = $p['date_of_birth'] !== null && $there->date_of_birth === $p['date_of_birth'];
                    $samePhone = $p['phone_mobile'] !== null && str_contains((string) $there->phone_digits, substr(preg_replace('/\D/', '', $p['phone_mobile']), -9));
                    if ($sameBirth || $samePhone) {
                        $p['skip'] = true;
                        $p['existing_id'] = $there->id;
                        break;
                    }
                    $warnings[] = ['line' => $line, 'message' => __('Someone called :name is already on record. This row is loaded as another person; if it is the same person, take the row out.', ['name' => $p['first_name'].' '.$p['last_name']])];
                }
            }

            if ($p['skip']) {
                $skipped++;
            }

            if ($p['first_name'] !== null && $p['last_name'] !== null) {
                foreach (array_unique([self::nameKey($p['first_name'], $p['middle_name'], $p['last_name']),
                    self::nameKey($p['first_name'], '', $p['last_name'])]) as $name) {
                    $sheetNames[$name][] = count($people);
                }
            }

            $people[] = $p;
        }

        // 2. father, mother, husband or wife: a row of the sheet, or someone already on record
        $numberToIndex = [];
        foreach ($people as $index => $p) {
            if ($p['member_number'] !== null) {
                $numberToIndex[mb_strtolower($p['member_number'])] = $index;
            }
        }

        $links = 0;
        foreach ($people as $index => &$p) {
            $p['links'] = [];
            foreach ($p['refs'] as $kind => $ref) {
                if ($ref === '') {
                    continue;
                }
                $label = ['father' => __('father'), 'mother' => __('mother'), 'spouse' => __('husband or wife')][$kind];
                $key = mb_strtolower($ref);
                $nameKey = self::nameKey($ref, '', '');
                $target = null;

                if (isset($numberToIndex[$key])) {
                    $target = ['row' => $numberToIndex[$key]];
                } elseif (isset($byNumber[$key])) {
                    $target = ['id' => $byNumber[$key]->id];
                } else {
                    $inSheet = array_values(array_unique($sheetNames[$nameKey] ?? []));
                    $onRecord = $byName[$nameKey] ?? [];
                    if (count($inSheet) === 1) {
                        $target = ['row' => $inSheet[0]];
                    } elseif (count($inSheet) > 1) {
                        $errors[] = ['line' => $p['line'], 'message' => __('The :what ":value" matches more than one row. Use the member number, or add a middle name to tell them apart.', ['what' => __($label), 'value' => $ref])];

                        continue;
                    } elseif (count($onRecord) === 1) {
                        $target = ['id' => $onRecord[0]->id];
                    } elseif (count($onRecord) > 1) {
                        $errors[] = ['line' => $p['line'], 'message' => __('The :what ":value" matches more than one person already on record. Use the member number.', ['what' => __($label), 'value' => $ref])];

                        continue;
                    }
                }

                if ($target === null) {
                    $errors[] = ['line' => $p['line'], 'message' => __('The :what ":value" is not a row of this sheet and is not on record. Write the name exactly as on that person\'s own row.', ['what' => __($label), 'value' => $ref])];
                } elseif (($target['row'] ?? null) === $index) {
                    $errors[] = ['line' => $p['line'], 'message' => __('The :what is the person themself.', ['what' => __($label)])];
                } else {
                    $p['links'][$kind] = $target;
                    $links++;
                }
            }
            unset($p['refs']);
        }
        unset($p);

        // 3. what would be created besides people
        $newHouseholds = $newGroups = [];
        foreach ($people as $p) {
            if ($p['skip']) {
                continue;
            }
            if ($p['household'] !== null && ! isset($households[mb_strtolower($p['household'])])) {
                $newHouseholds[mb_strtolower($p['household'])] = $p['household'];
            }
            foreach ($p['groups'] as $group) {
                if (! isset($groups[mb_strtolower($group)])) {
                    $newGroups[mb_strtolower($group)] = $group;
                }
            }
        }

        usort($errors, fn ($a, $b) => $a['line'] <=> $b['line']);

        return [
            'people' => $people, 'errors' => $errors, 'warnings' => $warnings, 'skipped' => $skipped,
            'new_households' => array_values($newHouseholds), 'new_groups' => array_values($newGroups), 'links' => $links,
        ];
    }

    private function pick(string $value, array $choices, string $what, callable $fail): mixed
    {
        if ($value === '') {
            return null;
        }
        $key = mb_strtolower(trim($value));
        if (! array_key_exists($key, $choices)) {
            $fail(__('":value" is not understood as the :what.', ['value' => $value, 'what' => __($what)]));

            return null;
        }

        return $choices[$key];
    }

    private function date(string $value, string $what, string $today, callable $fail): ?string
    {
        if ($value === '') {
            return null;
        }

        $date = null;
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $value, $m)) {
            $date = [$m[1], $m[2], $m[3]];
        } elseif (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})$#', $value, $m)) {
            $date = [$m[3], $m[2], $m[1]];        // day first, as written in East Africa
        } elseif (preg_match('/^\d{4}$/', $value)) {
            $fail(__('The :what ":value" is only a year; give the full date or leave it empty.', ['what' => __($what), 'value' => $value]));

            return null;
        }

        if ($date === null || ! checkdate((int) $date[1], (int) $date[2], (int) $date[0])) {
            $fail(__('The :what ":value" is not a date. Write it as day/month/year, such as 14/03/1985.', ['what' => __($what), 'value' => $value]));

            return null;
        }

        $iso = (new DateTimeImmutable)->setDate((int) $date[0], (int) $date[1], (int) $date[2])->format('Y-m-d');
        if ($iso > $today) {
            $fail(__('The :what :value is in the future.', ['what' => __($what), 'value' => $value]));

            return null;
        }
        if ($iso < '1900-01-01') {
            $fail(__('The :what :value is too long ago to be right.', ['what' => __($what), 'value' => $value]));

            return null;
        }

        return $iso;
    }

    private static function nameKey(?string $first, ?string $middle, ?string $last): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', "{$first} {$middle} {$last}")));
    }

    // ---- loading ----------------------------------------------------------------

    /**
     * Write a checked sheet. Call inside a transaction; throws on the first
     * thing the database refuses, so nothing is half loaded.
     *
     * @param  array{people: list<array>}  $checked  the result of check(), without errors
     * @return array{people: int, households: int, groups: int, family_links: int, group_places: int}
     */
    public function load(array $checked): array
    {
        $db = $this->db;
        $church = $this->churchId;
        $today = (string) $db->scalar('select church_today(?)', [$church]);
        $counts = ['people' => 0, 'households' => 0, 'groups' => 0, 'family_links' => 0, 'group_places' => 0];

        $households = $db->table('households')->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id])->all();
        $groups = $db->table('groups')->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id])->all();
        $memberRole = $db->table('group_roles')->where('name', 'Member')->value('id')
            ?? $db->table('group_roles')->orderByDesc('sort_order')->value('id');
        $groupType = $db->table('group_types')->orderBy('sort_order')->value('id');

        $people = $checked['people'];
        $ids = [];

        foreach ($people as $index => $p) {
            if ($p['skip']) {
                $ids[$index] = $p['existing_id'];

                continue;
            }

            $ids[$index] = $db->table('people')->insertGetId([
                'church_id' => $church,
                'member_number' => $p['member_number'], 'title' => $p['title'], 'first_name' => $p['first_name'],
                'middle_name' => $p['middle_name'], 'last_name' => $p['last_name'], 'maiden_name' => $p['maiden_name'],
                'preferred_name' => $p['preferred_name'], 'gender' => $p['gender'], 'date_of_birth' => $p['date_of_birth'],
                'marital_status' => $p['marital_status'] ?? (isset($p['links']['spouse']) ? 'married' : null),
                'membership_status' => $p['membership_status'], 'email' => $p['email'],
                'phone_mobile' => $p['phone_mobile'], 'phone_alt' => $p['phone_alt'], 'address_line1' => $p['address_line1'],
                'city' => $p['city'], 'region' => $p['region'], 'occupation' => $p['occupation'], 'notes' => $p['notes'],
            ]);
            $counts['people']++;

            if ($p['baptism_date'] !== null) {
                $db->table('membership_events')->insert([
                    'church_id' => $church, 'person_id' => $ids[$index], 'event_type' => 'baptism',
                    'event_date' => $p['baptism_date'], 'notes' => 'From the members spreadsheet',
                ]);
            }

            if ($p['household'] !== null) {
                $key = mb_strtolower($p['household']);
                if (! isset($households[$key])) {
                    $households[$key] = $db->table('households')->insertGetId(['church_id' => $church, 'name' => $p['household']]);
                    $counts['households']++;
                }
                $db->table('household_members')->insert([
                    'church_id' => $church, 'household_id' => $households[$key], 'person_id' => $ids[$index],
                    'role' => $p['household_role'], 'is_primary' => true,
                ]);
                if ($p['household_role'] === 'head') {
                    $db->table('households')->where('id', $households[$key])->whereNull('head_person_id')->update([
                        'head_person_id' => $ids[$index], 'address_line1' => $p['address_line1'], 'city' => $p['city'],
                        'region' => $p['region'], 'phone' => $p['phone_mobile'],
                    ]);
                }
            }

            foreach ($p['groups'] as $group) {
                $key = mb_strtolower($group);
                if (! isset($groups[$key])) {
                    $groups[$key] = $db->table('groups')->insertGetId(['church_id' => $church, 'group_type_id' => $groupType, 'name' => $group]);
                    $counts['groups']++;
                }
                $db->table('group_memberships')->insert([
                    'church_id' => $church, 'group_id' => $groups[$key], 'person_id' => $ids[$index],
                    'role_id' => $memberRole, 'start_date' => $today,
                ]);
                $counts['group_places']++;
            }
        }

        // family links, once everyone has an id
        $married = [];
        foreach ($people as $index => $p) {
            foreach ($p['links'] as $kind => $target) {
                $other = $target['id'] ?? $ids[$target['row']];

                if ($kind === 'spouse') {
                    $pair = [$ids[$index], $other];
                    sort($pair);
                    $pairKey = implode('|', $pair);
                    if (isset($married[$pairKey]) || ($p['skip'] && ($people[$target['row'] ?? -1]['skip'] ?? true))) {
                        continue;       // written from the other row, or both were already on record
                    }
                    $married[$pairKey] = true;
                    $exists = $db->table('marriages')->where('spouse_a_id', $pair[0])->where('spouse_b_id', $pair[1])->whereNull('end_date')->exists();
                    if (! $exists) {
                        $db->table('marriages')->insert(['church_id' => $church, 'spouse_a_id' => $pair[0], 'spouse_b_id' => $pair[1]]);
                        $counts['family_links']++;
                    }
                } elseif (! $p['skip']) {
                    $db->table('parent_child')->insertOrIgnore([
                        'church_id' => $church, 'parent_id' => $other, 'child_id' => $ids[$index], 'relationship_type' => 'biological',
                    ]);
                    $counts['family_links']++;
                }
            }
        }

        return $counts;
    }
}
