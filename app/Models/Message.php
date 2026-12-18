<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    protected $table = 'messages';

    protected $hidden = ['image_path'];

    protected $fillable = [
        'conversation_id',
        'sender_id',
        'body',
        'image_path',
        'delivered_at',
        'seen_at',
    ];

    protected $casts = [
        'delivered_at' => 'datetime',
        'seen_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function conversation()
    {
        return $this->belongsTo(related: Conversation::class, foreignKey: 'conversation_id');
    }

    public function sender()
    {
        return $this->belongsTo(related: User::class, foreignKey: 'sender_id');
    }
}