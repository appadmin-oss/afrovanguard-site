# 0101: COI as actions, and a Lead's circle counts as theirs

- **Status:** accepted, 2026-12-22
- **Owner:** the Circle of Influence

## Context

The owner said: "The COI just seems like a bunch of words from the brief, no action. Also, a member is considered with no circle when they are in a circle created by them."

- **Words, no action:**
  - The Overview described the circle but asked nothing of the person, apart from the first steps.
  - Its sessions card told a Lead "your Lead sends the invitation".
  - The tools that do things (schedule, mark who came, record commitments, check in on a partner) were on other tabs, with nothing pointing to them.
- **No circle:** "has a circle" meant only "has a place as a member". A Lead who sits in no circle above was therefore told "You are not in a circle yet — Find a circle", right next to "You lead Builders Circle".
  - Find a circle told them they were on the waiting list, but Leads are left off that list.
  - The top of the ladder was told to join a circle for their level, though nobody can lead one for them.
- **Partners:** partners were paired only when someone joined through the app. A circle filled any other way stayed unpaired, so "paired as soon as the circle has two members" was false.

## Decision

1. **`Circles::standing()`** is the one answer to where a person stands: member, lead, pending or none.
   - A Lead's own circle is their circle (`in_circle`).
   - `needs_above` (the Rule of Continuity) applies only to a Lead below the top.
   - The top (`Circles::isTop`, when Leads must be a level up) is never sent to find a circle above and is never on the waiting list.
2. **A Lead with no other circle gets Lead first steps:**
   - profile;
   - charter;
   - the circle opened;
   - two members;
   - the first session;
   - attendance and commitments marked.
3. **`CoiActions::for()`** builds the Overview's "What to do now" list from the person's real state. Each action links to the form that does it. Most urgent first, at most six.
   - **For a Lead:**
     - answer join requests;
     - mark who came to a held session;
     - record commitments;
     - schedule the next session;
     - a circle with no members.
   - **For a member:**
     - check in on a partner's commitment;
     - come to, or join, the next session;
     - keep their own commitment.
   - **For a Lead below the top:** join a circle from a level above.
4. **`Circles::partnersOf()`** pairs a circle of two or more members the moment anyone looks.

## Consequences

- Nothing in the list writes anything. The forms keep their own checks.
- Undoing (1) brings back "not in a circle" for Leads.
- Tests: `tests/coiactions.test.php`; `coiflow` is split into its Lead and waiting cases.
