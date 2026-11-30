import type { CourseData } from './CourseModal';

const labels: Array<[string, 'courseCode' | 'section' | 'instructors' | 'term']> = [
  ['Course Code', 'courseCode'],
  ['Section', 'section'],
  ['Faculty/Instructors', 'instructors'],
  ['Term', 'term'],
];

export function SubmittedCourseDetails({ course }: { course: CourseData }) {
  return (
    <div className="space-y-3">
      <p className="text-sm text-muted-foreground">Library staff change these course details after submission.</p>
      <dl className="grid gap-3 sm:grid-cols-2">
        {labels.map(([label, key]) => (
          <div key={key} className="min-w-0 space-y-1">
            <dt className="text-sm font-medium">{label}</dt>
            <dd className="break-words text-sm text-muted-foreground">{course[key] || 'Not provided'}</dd>
          </div>
        ))}
      </dl>
    </div>
  );
}
