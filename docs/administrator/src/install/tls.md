## Configuring TLS/SSL

You should configure a valid certificate and use TLS/SSL in most cases,
one exception being wanting to use the Tor network.

The `bin/configure` script is capable of setting this up for you if you use a
Docker container. Otherwise, using [certbot](https://certbot.eff.org/) and
[Let's Encrypt](https://letsencrypt.org/) is recommended

There are multiple approaches to achieve this, among which are using
your own (non-self) signed certificate, or using a proxy service
capable of either proxying an HTTP connection to HTTPS (not
recommended) or an HTTPS connection to HTTPS. For this approach,
follow the instructions of your proxy service provider, but generally
you'll use a self signed certificate, which the configuration script
can generate.

### Mail server

GNU social sends emails to recover passwords, verify addresses and notify, if enabled. How is defined
by `MAILER_DSN` in `.env.local`: `sendmail://default` uses the mail server of the machine, and
`smtp://user:password@mail.example.net:587` another one. See the [Symfony
documentation](https://symfony.com/doc/current/mailer.html#transport-setup) for the others.

The mail server needs its own certificate if it has a different domain than the node. The
container for it isn't ready for use, so use an external one.

### Using your own certificate

If you prefer to not use Let's Encrypt, or the docker container, pick
`mixed` and uncheck the `certbot` service or pick `external`.

With the `nginx` container, place the certificate and its key in the folder
`docker/certbot/.files/live/$HOSTNAME/`, as `fullchain.pem` and `privkey.pem`, where
`$HOSTNAME` is the name where you want to host your node, such as
`social.yourdomain`, and restart it with `docker-compose restart nginx`. Do the same after
renewing it.

Other servers only accept certificates that are valid, so you can't federate with a self signed one.
