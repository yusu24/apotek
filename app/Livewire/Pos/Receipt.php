<?php

namespace App\Livewire\Pos;

use Livewire\Component;
use Livewire\Attributes\Layout;
use App\Models\Sale;

#[Layout('layouts.print')]
class Receipt extends Component
{
    public $sale;
    public $saleId;
    public $paperSize;
    public $printMode;
    public $autoprint = true;

    public function mount($id)
    {
        $this->sale = Sale::with(['saleItems.product.category', 'saleItems.unit', 'user', 'customer', 'receivables'])->find($id);
        
        if (!$this->sale) {
            abort(404);
        }

        $this->paperSize = \App\Models\Setting::get('pos_paper_size', '58mm');
        $this->printMode = \App\Models\Setting::get('pos_print_mode', 'graphic');
        $this->autoprint = request()->query('autoprint', 'true') === 'true';
    }

    public function render()
    {
        return view('livewire.pos.receipt');
    }
}
