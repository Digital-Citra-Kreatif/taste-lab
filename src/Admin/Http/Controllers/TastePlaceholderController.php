<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/**
 * Serves placeholder Inertia pages for W0 navigation routes until their
 * owning workstreams implement full features.
 */
final class TastePlaceholderController
{
    public function projectsIndex(): Response
    {
        return $this->placeholder('Taste/Projects/Index', 'Projects', 'Browse and create taste evaluation projects.');
    }

    public function projectsCreate(): Response
    {
        return $this->placeholder('Taste/Projects/Create', 'New project', 'Create a project and define its brief.');
    }

    public function projectsShow(string $project): Response
    {
        return $this->placeholder('Taste/Projects/Show', 'Project overview', 'Brief, evaluation, profile, create and history tabs.', [
            'projectId' => $project,
        ]);
    }

    public function projectsEvaluation(string $project): Response
    {
        return $this->placeholder('Taste/Projects/Evaluation', 'Evaluation', 'Start, resume, reset or restore evaluation sessions.', [
            'projectId' => $project,
        ]);
    }

    public function projectsSwipe(string $project): Response
    {
        return $this->placeholder('Taste/Projects/Swipe', 'Swipe session', 'Full-screen design selection mode.', [
            'projectId' => $project,
        ]);
    }

    public function projectsProfile(string $project): Response
    {
        return $this->placeholder('Taste/Projects/Profile', 'Taste profile', 'Review board, overrides and profile versions.', [
            'projectId' => $project,
        ]);
    }

    public function projectsCreateRuns(string $project): Response
    {
        return $this->placeholder('Taste/Projects/CreateRuns', 'Create', 'Generated briefs, tokens, HTML directions and review sheets.', [
            'projectId' => $project,
        ]);
    }

    public function libraryIndex(): Response
    {
        return $this->placeholder('Taste/Library/Index', 'Design library', 'Filter and browse captured reference websites.');
    }

    public function libraryShow(string $design): Response
    {
        return $this->placeholder('Taste/Library/Show', 'Design detail', 'Screenshots, measured values, AI tags and swipe stats.', [
            'designId' => $design,
        ]);
    }

    public function libraryCoverage(): Response
    {
        return $this->placeholder('Taste/Library/Coverage', 'Coverage dashboard', 'Attribute coverage, gaps and embedding projection.');
    }

    public function libraryReviewQueue(): Response
    {
        return $this->placeholder('Taste/Library/ReviewQueue', 'Review queue', 'Designs awaiting quality gate review.');
    }

    public function librarySources(): Response
    {
        return $this->placeholder('Taste/Library/Sources', 'Sources & crawls', 'Curated galleries, seed lists and crawl runs.');
    }

    public function taxonomyIndex(): Response
    {
        return $this->placeholder('Taste/Taxonomy/Index', 'Taxonomy', 'Versioned design attributes, scales and Decisions instructions.');
    }

    public function aiUsage(): Response
    {
        return $this->placeholder('Taste/Ai/Usage', 'AI usage', 'Spend and token usage by task, tier, model and day.');
    }

    public function aiCalls(): Response
    {
        return $this->placeholder('Taste/Ai/Calls', 'AI call log', 'Recorded AI requests, fallbacks, latencies and costs.');
    }

    /** @param  array<string, mixed>  $props */
    private function placeholder(string $component, string $title, string $description, array $props = []): Response
    {
        return Inertia::render($component, [
            'title' => $title,
            'description' => $description,
            ...$props,
        ]);
    }
}
