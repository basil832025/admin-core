<?php

if (! function_exists('front_view')) {
    function front_view(string $view, ?string $theme = null): string
    {
        $configuredTheme = trim((string) ($theme ?? config('project.theme', '3piroga')));
        $view = ltrim($view, '.');

        $themes = collect([$configuredTheme, '3piroga'])
            ->filter()
            ->unique()
            ->values();

        foreach ($themes as $candidateTheme) {
            $namespacedView = 'front.' . $candidateTheme . '::' . $view;
            if (view()->exists($namespacedView)) {
                return $namespacedView;
            }

            $themedView = 'front.' . $candidateTheme . '.' . $view;
            if (view()->exists($themedView)) {
                return $themedView;
            }
        }

        return $view;
    }
}

// Never fall back to another storefront's email templates.
function project_mail_view(string $template): string
{
    return 'front.' . config('project.name') . '::emails.' . $template;
}

function project_mail_subject(string $key, array $replace = [], string $locale = 'uk'): string
{
    $subjects = require view()->getFinder()->find(project_mail_view('subjects'));
    $subject = $subjects[$key] ?? null;
    if (is_array($subject)) {
        $subject = $subject[$locale] ?? $subject['uk'] ?? null;
    }

    if (! is_string($subject) || trim($subject) === '') {
        throw new LogicException("Missing mail subject [{$key}] for project " . config('project.name'));
    }

    return strtr($subject, $replace);
}
