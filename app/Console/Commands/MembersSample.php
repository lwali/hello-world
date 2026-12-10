<?php

namespace App\Console\Commands;

use App\Database\Write;
use App\Exceptions\DatabaseRefusal;
use App\People\MemberSheet;
use App\People\SampleMembers;
use App\Tenancy\ChurchContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MembersSample extends Command
{
    protected $signature = 'members:sample
        {--church= : Code of the church to load the made-up members into}
        {--file= : Write them as a spreadsheet here instead, to load on the screen}
        {--households=60 : How many households to make up}';

    protected $description = 'Made-up members, families and groups for a test church (never real people)';

    public function handle(ChurchContext $context): int
    {
        $rows = (new SampleMembers)->rows((int) $this->option('households'));

        if ($file = $this->option('file')) {
            MemberSheet::write($file, $rows);
            $this->info(count($rows)." made-up people written to {$file}. Load it under People > Load from a spreadsheet.");

            return self::SUCCESS;
        }

        $church = DB::connection(config('database.owner_connection'))->table('churches')->where('code', $this->option('church'))->first();

        if (! $church) {
            $this->error('Give --church=<code of an existing church>, or --file=<where to write the spreadsheet>.');

            return self::FAILURE;
        }

        if (app()->environment('production') && ! $this->confirm("Load made-up people into {$church->name} on this live system?")) {
            return self::FAILURE;
        }

        // loaded as a user of the church who may manage members, through the same
        // path as the screen, so every rule of the database applies
        $user = DB::connection(config('database.owner_connection'))->selectOne(
            "select cu.user_id from church_users cu
               join church_user_roles cur on cur.church_id = cu.church_id and cur.user_id = cu.user_id
               join role_permissions rp on rp.church_id = cur.church_id and rp.role_id = cur.role_id and rp.permission_code = 'members.manage'
              where cu.church_id = ? and cu.is_active limit 1", [$church->id]);

        if (! $user) {
            $this->error("{$church->name} has no user who may manage members yet. Set the church up first.");

            return self::FAILURE;
        }

        try {
            $counts = $context->run($church->id, $user->user_id, function () use ($church, $rows) {
                $sheet = new MemberSheet(DB::connection('staff'), $church->id);
                $checked = $sheet->check(array_map(
                    fn ($row, $index) => ['line' => $index + 3, 'values' => array_map('strval', $row) + array_fill_keys(array_keys(MemberSheet::COLUMNS), '')],
                    $rows, array_keys($rows)
                ));

                foreach (array_slice($checked['errors'], 0, 10) as $error) {
                    $this->error("Row {$error['line']}: {$error['message']}");
                }

                return $checked['errors'] === [] ? Write::run(fn () => $sheet->load($checked)) + ['skipped' => $checked['skipped']] : null;
            });
        } catch (DatabaseRefusal $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($counts === null) {
            return self::FAILURE;
        }

        $this->info("{$church->name}: {$counts['people']} people added ({$counts['skipped']} were already there), {$counts['households']} households, {$counts['family_links']} family links, {$counts['groups']} new groups.");

        return self::SUCCESS;
    }
}
