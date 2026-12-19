
## Amended 2026-12-19: regular activities and the calendar filter

The owner wants the community series on the calendar after all. The plan says only how often they happen, not which day, so they are not guessed into dates. `Plan2027::REGULAR` lists them, with how often, in a "Regular activities" panel beside the calendar from January 2027. When staff set a day, they add the item as a repeating event and it shows on the grid like any other.

The day-by-day view now has a filter row: Events, Projects, Programme and Africa GATES, plus Yours and Birthdays for members. Members also get a "Members only" switch. Each button hides its kind on both the grid and the list. The choice is kept in the browser (`localStorage` key `avcal-filter`) and is read out to screen readers. Without JavaScript, the row stays hidden and everything shows.
