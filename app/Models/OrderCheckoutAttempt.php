<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class OrderCheckoutAttempt extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['result'];
    protected $casts = ['result' => 'encrypted:array'];
}
