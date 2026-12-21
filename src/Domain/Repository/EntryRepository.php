<?php
namespace Budgetcontrol\jobs\Domain\Repository;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

class EntryRepository extends Repository {

    /**
     * Retrieves the entry of the current time.
     *
     * @return Entry|null The entry of the current time, or null if not found.
     */
    public function entryOfCurrentTime()
    {
        $query = "SELECT id, workspace_id
            FROM entries 
            WHERE date_time <= ?
            AND deleted_at IS NULL 
            AND planned = true;";
        $results = DB::select($query, [Carbon::now()->format('Y-m-d H:i:s')]);

        if(empty($results)) {
            return null;
        }

        return $results;
    
    }

}
