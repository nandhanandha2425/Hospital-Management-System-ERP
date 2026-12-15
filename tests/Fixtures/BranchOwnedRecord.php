<?php

namespace Tests\Fixtures;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Test-only branch-owned model, backed by a table created on demand. */
class BranchOwnedRecord extends Model
{
    use BelongsToBranch;

    protected $table = 'test_branch_records';

    protected $fillable = ['label', 'branch_id'];

    public static function createTable(): void
    {
        Schema::create('test_branch_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained();
            $table->string('label');
            $table->timestamps();
        });
    }
}
