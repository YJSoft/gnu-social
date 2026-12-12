# VideoEncoder plugin for GNU social

(c) 2020-2021 Free Software Foundation, Inc

## About

This plugin shows the player for videos, and uses FFmpeg, through PHP-FFMpeg, to find out their size and to resize animated
GIFs.

It needs the `ffmpeg` and `ffprobe` commands.

## Settings

Make sure you've set `upload_max_filesize` and `post_max_size` in `php.ini` to be large enough for the videos that you want
to allow, as well as `attachments: file_quota`, in *Site settings › Attachments*.
