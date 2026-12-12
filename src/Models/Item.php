<?php

namespace ClarionApp\ListsBackend\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;

class Item extends Model
{
    use HasFactory, EloquentMultiChainBridge;

    protected $table = 'clarion_app_lists_items';

    /**
     * position is fillable for the package's own writes, which always build an
     * item from explicit attributes; a request entry is never mass-assigned.
     */
    protected $fillable = ['name', 'item_list_id', 'position'];

    protected $casts = [
        'position' => 'integer',
    ];

    public function itemList()
    {
        return $this->belongsTo(ItemList::class);
    }
}
