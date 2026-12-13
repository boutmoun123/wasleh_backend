@php
    $language = $language ?? 'en';
    $isArabic = $language === 'ar';
    $basic = $profile->basic_info ?? [];
    $labels = $isArabic
        ? ['summary' => 'الملخص المهني', 'skills' => 'المهارات', 'experience' => 'الخبرات العملية', 'education' => 'التعليم', 'languages' => 'اللغات', 'portfolio' => 'معرض الأعمال', 'certificates' => 'الشهادات والدورات', 'references' => 'المراجع المهنية', 'present' => 'حتى الآن']
        : ['summary' => 'Professional Summary', 'skills' => 'Skills', 'experience' => 'Work Experience', 'education' => 'Education', 'languages' => 'Languages', 'portfolio' => 'Portfolio', 'certificates' => 'Certificates', 'references' => 'Professional References', 'present' => 'Present'];
    $localized = static fn (array $item, string $arabic, string $english, string $legacy = ''): string =>
        (string) (($isArabic ? ($item[$arabic] ?? null) : ($item[$english] ?? null)) ?: ($item[$legacy] ?? $item[$arabic] ?? $item[$english] ?? ''));
@endphp
<!doctype html>
<html lang="{{ $language }}" dir="{{ $isArabic ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <title>{{ $basic['cvName'] ?? $basic['cv_name'] ?? $user->name }} - Resume</title>
    <style>
        @page { margin: 32px 38px; }
        body { color: #111; font-family: DejaVu Sans, Arial, sans-serif; font-size: 10.5px; line-height: 1.45; margin: 0; text-align: {{ $isArabic ? 'right' : 'left' }}; }
        h1 { font-size: 22px; line-height: 1.2; margin: 0 0 4px; }
        h2 { border-bottom: 1px solid #222; font-size: 12px; margin: 18px 0 7px; padding-bottom: 3px; }
        h3 { font-size: 11px; margin: 0; }
        p { margin: 3px 0; }
        ul { margin: 5px 18px; padding: 0; }
        li { margin-bottom: 2px; }
        .contact { margin-bottom: 8px; }
        .job-title { font-size: 12px; font-weight: bold; margin-bottom: 6px; }
        .entry { margin-bottom: 10px; page-break-inside: avoid; }
        .meta { color: #333; }
    </style>
</head>
<body>
    <header>
        <h1>{{ $user->name }}</h1>
        <div class="job-title">{{ $localized($basic, 'job_title_ar', 'job_title_en') }}</div>
        <div class="contact">{{ collect([$user->email, $user->phone, $basic['city'] ?? null, $basic['country'] ?? null])->filter()->implode(' | ') }}</div>
    </header>

    @if(! empty($basic['summary_en']) || ! empty($basic['summary_ar']))
        <section>
            <h2>{{ $labels['summary'] }}</h2>
            <p>{{ $localized($basic, 'summary_ar', 'summary_en') }}</p>
        </section>
    @endif

    @foreach(['skills', 'languages'] as $section)
        @if(! empty($profile->$section))
            <section>
                <h2>{{ $labels[$section] }}</h2>
                <p>{{ collect($profile->$section)->map(fn ($item) => is_array($item) ? ($item['name'].(! empty($item['level']) ? ' ('.$item['level'].')' : '')) : $item)->implode(' | ') }}</p>
            </section>
        @endif
    @endforeach

    @if(! empty($profile->experience))
        <section>
            <h2>{{ $labels['experience'] }}</h2>
            @foreach($profile->experience as $item)
                <div class="entry">
                    <h3>{{ $localized($item, 'titleAr', 'titleEn', 'title') }} — {{ $localized($item, 'companyAr', 'companyEn', 'company') }}</h3>
                    <p class="meta">
                        {{ $item['from'] ?? $item['start_date'] ?? '' }} -
                        {{ ! empty($item['isCurrent']) ? $labels['present'] : ($item['to'] ?? $item['end_date'] ?? '') }}
                        @if(empty($item['from']) && empty($item['start_date']) && isset($item['years'])){{ $item['years'] }} years @endif
                    </p>
                    <p>{{ $localized($item, 'descAr', 'descEn', 'description') }}</p>
                    @if(! empty($item['achievements']))
                        <ul>@foreach($item['achievements'] as $achievement)<li>{{ $achievement }}</li>@endforeach</ul>
                    @endif
                </div>
            @endforeach
        </section>
    @endif

    @if(! empty($profile->education))
        <section>
            <h2>{{ $labels['education'] }}</h2>
            @foreach($profile->education as $item)
                <div class="entry">
                    <h3>{{ $localized($item, 'degreeAr', 'degreeEn', 'degree') }} — {{ $localized($item, 'majorAr', 'majorEn', 'field') }}</h3>
                    <p>{{ $localized($item, 'instAr', 'instEn', 'institution') }}</p>
                    <p>{{ $item['from'] ?? '' }} - {{ ! empty($item['isCurrent']) ? $labels['present'] : ($item['to'] ?? $item['year'] ?? '') }}</p>
                </div>
            @endforeach
        </section>
    @endif

    @foreach(['portfolio', 'certificates', 'references'] as $section)
        @if(! empty($profile->$section))
            <section>
                <h2>{{ $labels[$section] }}</h2>
                @foreach($profile->$section as $item)
                    <div class="entry">
                        <h3>{{ $item['title'] ?? $item['name'] ?? '' }}</h3>
                        @if($section === 'portfolio')
                            <p>{{ $item['description'] ?? '' }}</p>
                        @elseif($section === 'certificates')
                            <p>{{ $item['issuer'] ?? '' }} | {{ $item['date'] ?? '' }}</p>
                        @else
                            <p>{{ $item['position'] ?? '' }} | {{ $item['company'] ?? '' }}</p>
                            <p>{{ collect([$item['phone'] ?? null, $item['email'] ?? null])->filter()->implode(' | ') }}</p>
                        @endif
                        @if(! empty($item['url']))<p>{{ $item['url'] }}</p>@endif
                    </div>
                @endforeach
            </section>
        @endif
    @endforeach
</body>
</html>
