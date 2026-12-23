<?php

namespace Database\Seeders;

use App\Models\JobTitle;
use Illuminate\Database\Seeder;

class JobTitleSeeder extends Seeder
{
    public function run(): void
    {
        $titles = [
            ['name' => 'Software Engineer', 'description' => 'Designs, builds, and maintains software applications.'],
            ['name' => 'Senior Software Engineer', 'description' => 'Leads technical design and mentors engineering team members.'],
            ['name' => 'System Administrator', 'description' => 'Manages servers, networks, and internal IT infrastructure.'],
            ['name' => 'Accountant', 'description' => 'Handles daily bookkeeping, invoices, and financial reconciliations.'],
            ['name' => 'Senior Accountant', 'description' => 'Oversees financial reporting, audits, and accounting operations.'],
            ['name' => 'Financial Analyst', 'description' => 'Analyzes budgets, costs, and financial performance trends.'],
            ['name' => 'HR Executive', 'description' => 'Supports recruitment, onboarding, and employee relations.'],
            ['name' => 'Payroll Specialist', 'description' => 'Processes employee payroll, benefits, and statutory filings.'],
            ['name' => 'Operations Supervisor', 'description' => 'Coordinates daily office operations and facility logistics.'],
            ['name' => 'Administrative Assistant', 'description' => 'Assists teams with documentation, scheduling, and office support.'],
        ];

        foreach ($titles as $title) {
            JobTitle::query()->updateOrCreate(
                ['normalized_name' => JobTitle::normalize($title['name'])],
                [
                    'name' => $title['name'],
                    'description' => $title['description'],
                    'is_active' => true,
                ],
            );
        }
    }
}
