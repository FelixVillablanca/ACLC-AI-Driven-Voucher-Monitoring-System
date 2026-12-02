<?php

namespace App\Http\Requests\Reports;

/**
 * POST /api/v1/supervisor/reports (and GET …/preview): "Generate company report" (user decision 2026-11-29).
 * Officers report on their own departments only, so the COMPANY-WIDE monthly / quarterly reports are made here (or by
 * the automatic monthly job). type monthly (period "2026-10") | quarterly ("2026-Q3"); includes as for officers.
 * No department, no date-range type. The period can't start in the future (GenerateReportRequest::after).
 */
class SupervisorGenerateReportRequest extends GenerateReportRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['required', 'in:monthly,quarterly'],
            'period' => ['required', 'string', 'max:10'],
            'includes' => ['nullable', 'array'],
            'includes.summary' => ['boolean'],
            'includes.breakdown' => ['boolean'],
            'includes.flagged' => ['boolean'],
            'includes.forecast' => ['boolean'],
        ];
    }

    public function messages(): array
    {
        return ['type.in' => 'Pick Monthly or Quarterly.', 'period.required' => 'Pick the period.'];
    }
}
