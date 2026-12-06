<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The default packaging ("Belum dikemas") stands for "no packaging": the phone parcel form saves it on every
     * parcel. Treat it like a service, so it has no stock limit and costs nothing.
     */
    public function up(): void
    {
        DB::table('products')->where('tipe', 'kemasan')->where('is_default', 1)
            ->update(['is_service' => true, 'hpp' => 0]);
    }

    public function down(): void
    {
        DB::table('products')->where('tipe', 'kemasan')->where('is_default', 1)->update(['is_service' => false]);
    }
};
