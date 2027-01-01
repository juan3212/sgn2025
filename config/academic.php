<?php

return [
    'behavior_subject_names' => array_values(array_filter(array_map(
        static fn (string $name): string => trim($name),
        explode(',', (string) env('ACADEMIC_BEHAVIOR_SUBJECTS', 'SCHOOL BEHAVIOR'))
    ))),
];
