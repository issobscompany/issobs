<?php

namespace App\Http\Controllers;

class SendMoneyController extends Controller
{
    public $amount;

    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index()
    {
        return view('salaries.sendMoney_index');
    }

    /** What the guard is sent after the transfer charge. */
    public function deductCharge($netSalary)
    {
        $this->amount = $netSalary <= 500 ? $netSalary - 0.5 : $netSalary - 5.00;
    }
}
