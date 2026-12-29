<?php

namespace Database\Seeders;

use App\Models\ExpenseType;
use Illuminate\Database\Seeder;

/**
 * A starting list of expense types for a security company (optional):
 *
 *   php artisan db:seed --class=ExpenseTypeSeeder
 *
 * Adds only the names that are missing, so it is safe to re-run. It creates no offices:
 * which office usually uses a type is set on Setup › Expense types.
 */
class ExpenseTypeSeeder extends Seeder
{
    public const TYPES = [
        'Accident Car', 'Background Checks', 'Bank Charges', 'Capital Expense on Office Rent', 'Cleaning & Sanitation',
        'Communication', 'Couriers & Deliveries Charges', 'Directors Loan', 'Donation',
        'Education Support, Training & Capacity Building', 'Enterprise & Business Promotion', 'Equipment Repairs',
        'Fees', 'Fixtures & Fittings', 'Fuel', 'Funeral Expenses', 'General Expenses', 'Gun Documentation', 'Imprest',
        'Insurance', 'Internet & Postpaid', 'IOU', 'License & Registration', 'Light & Heat', 'Loan', 'Loan for Phone',
        'Lubricant', 'Meal', 'Medicals', 'MoMo Charges', 'Motor Repairs', 'Office Equipment', 'Office Expense',
        'Office MoMo', 'Orientation', 'Overtime', 'PAYE - Tax', 'Print & Stationery', 'Recruitment', 'Rent',
        'Repairs of Office Building', 'Salary', 'Salary Advance', 'Scouting', 'Software', 'SSNIT', 'T&T Allowance',
        'Theft', 'Transport', 'Uniform & Logistics', 'Utilities', 'Vehicle', 'Vehicle Expense',
        'Vehicle Repairs & Maintenance', 'Water', 'Website', 'Welfare',
    ];

    public const ACCOMMODATION = ['Hostel Expense'];

    public function run(): void
    {
        foreach (self::TYPES as $name) {
            ExpenseType::named($name);
        }
        foreach (self::ACCOMMODATION as $name) {
            ExpenseType::named($name)->update(['is_accommodation' => true]);
        }
    }
}
