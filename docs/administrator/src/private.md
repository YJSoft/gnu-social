# Private node

With *Private site*, in *Site settings › Access and registration*, or in `social.local.yaml`:

```yaml
parameters:
  locals:
    gnusocial:
      site:
        private: true
```

 - Visitors have to log in to see anything, other than the pages about the node. Applications and other servers get an error
 - Files can only be seen by those who have logged in as well, since the web server doesn't have access to them
 - Notes can't be public: they're for this server only, or for the people they mention

So, it doesn't federate: people from other servers can't look for yours, subscribe to them nor see what they post.

It's a simple way of having a place to collaborate and to share things in a small group. However, GNU social is made for
the opposite, so what's a feature in a public node may be a leak in a private one. Don't rely on it for anything that
would be a problem if it was seen.

It's independent from registration. To choose who can join, also set *Close registration* and create the accounts with
[`bin/console app:user`](./configuration.md#users), or unset *New users can post right away* to approve them.

If it's undone, new notes federate as usual. The ones that were posted before are still only for this server.
