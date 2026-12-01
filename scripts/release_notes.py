"""Format and update the changelog section in a GitHub release description."""


START = "<!-- easywi:release-changelog:start -->"
END = "<!-- easywi:release-changelog:end -->"
MAX_RELEASE_BODY_BYTES = 125_000
GENERATED_BODY_BUDGET = 100_000


def render_release_notes(notes, channel, attachment):
    header = f"{START}\n\n"
    if channel:
        header += f"easywi-channel: {channel}\n\n"
    suffix = f"\n\n{END}\n"
    if not notes:
        notes = "Für diese Version wurden keine Changelog-Einträge hinterlegt."
    budget = GENERATED_BODY_BUDGET - len((header + suffix).encode("utf-8"))
    if len(notes.encode("utf-8")) > budget:
        truncated = f"\n\nWeitere Einträge stehen im vollständigen Changelog. {attachment}"
        prefix = notes.encode("utf-8")[:budget - len(truncated.encode("utf-8"))].decode("utf-8", errors="ignore")
        notes = (prefix.rsplit("\n", 1)[0].rstrip() or prefix.rstrip()) + truncated
    return header + notes + suffix


def merge_release_notes(original, notes):
    existing = original.strip()
    managed = notes.strip()
    if not managed or existing == managed:
        return original
    if existing.count(START) or existing.count(END):
        begin = existing.find(START)
        end = existing.find(END)
        if existing.count(START) != 1 or existing.count(END) != 1 or not 0 <= begin < end:
            raise ValueError("Malformed Easy-Wi release changelog markers")
        if not managed.startswith(START) or not managed.endswith(END):
            raise ValueError("Expected marked Easy-Wi release changelog")
        description = existing[:begin] + managed + existing[end + len(END):]
    elif existing.startswith(managed + "\n\n"):
        return original
    else:
        description = managed + ("\n\n" + existing if existing else "")
    description += "\n"
    if len(description.encode("utf-8")) > MAX_RELEASE_BODY_BYTES:
        raise ValueError("Combined GitHub release description exceeds its size limit")
    return description
