<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectLink;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectLink>
 */
class ProjectLinkFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'app' => 'runner',
            'machine_id' => fake()->uuid(),
            'machine' => 'Desktop',
            'app_project_id' => fake()->uuid(),
        ];
    }
}
