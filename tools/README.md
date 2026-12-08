# teams2talk

Moves Microsoft Teams channels into Nextcloud Talk, using CrewLedger's job chats where a
channel belongs to a job. Nothing in Teams is changed or deleted.

## What you need

- A Mac (or any computer with Python 3.9 or newer). Nothing to install.
- A Microsoft 365 admin account, the first time, to allow reading channel messages.
- A Nextcloud **app password** for an account that's a CrewLedger approver:
  Nextcloud › your avatar › Personal settings › Security › Devices & sessions › *Create new app password*.
- CrewLedger with your jobs loaded (the setup file), and each company's *Crew folders* set on the Companies tab. A job's chat is made if it doesn't have one yet; its files go in the job's crew-side folder.

## Steps

1. Put `teams2talk.py` in a new folder, open Terminal there and run:

       python3 teams2talk.py export

   Follow the sign-in instructions. Everything is saved under `teams-export/`, and a plan is written to `mapping.csv`.

2. Open `mapping.csv` in Numbers or Excel and check each row:

   | action  | what happens |
   |---------|--------------|
   | job     | goes into the CrewLedger job's chat (fill in `company` and `job_number`) |
   | room    | becomes its own chat, named by `room_name`, with the company's crew in it |
   | archive | no chat: history and files are saved to a folder only |
   | skip    | left behind |

   Save it as CSV.

3. See what would happen, without changing anything:

       python3 teams2talk.py import --server https://your-nextcloud --user yourname --dry-run

4. Run it for real (same command without `--dry-run`). You can stop and rerun at any time;
   finished work is skipped.

## What you get in each chat

- A **Teams history** thread with every post and reply, each starting with who wrote it and when.
  They're posted under your name, silently, so nobody gets notified.
- The channel's files, attachments and pictures in the chat's shared folder, under `Teams`.
- `Teams history.html`, a readable copy of the whole channel.

1:1 and group chats outside channels are not moved.
