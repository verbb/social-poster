# Front-End Submission
As you can save or update existing entries from the front-end of your site, so can you post to social media. Social Poster only posts to the accounts your form includes, so add at least one `socialPoster[accountHandle]` field, such as `socialPoster[facebook][autoPost]`, for each account you want to post to. A form with no `socialPoster` fields doesn't post anywhere, even when an account has auto-posting turned on.

You can set each option per-entry, just as you can through the control panel. Any option you leave out for an account in your form uses the default from that account's settings. This means that if an account has auto-posting turned off, you'll need to include its `autoPost` field for the entry to be posted.

Take the below example (cut down) code for updating an existing entry.

```twig
<form method="post" accept-charset="UTF-8">
    <input type="hidden" name="action" value="entries/save-entry">
    <input type="hidden" name="entryId" value="{{ entry.id }}">
    {{ csrfInput() }}

    <label for="autoPost">Post to Facebook?</label>
    <input type="hidden" name="socialPoster[facebook][autoPost]" value="0">
    <input id="autoPost" type="checkbox" name="socialPoster[facebook][autoPost]" value="1" checked>
    
    <textarea name="socialPoster[facebook][message]">Check out this amazing new post!</textarea>

    <input type="submit" value="Publish">
</form>
```

Here, we've used a checkbox to let the person submitting the form choose whether to post to social media. Browsers don't send an unticked checkbox, so the hidden field before it sends `0` instead. Without it, unticking the checkbox would fall back to the account's own auto-posting setting. All other fields can be used, as you can see we've done with the message textarea.

Options vary depending on your account provider, but are as below. Please note to update the first parameter to the handle used for your account. For example, where we have `socialPoster[facebook][autoPost]`, ensure that the handle for your Facebook account is indeed `facebook`, otherwise, change this to match the account handle.

Only the per-post options documented below are accepted. Account credentials, provider targets and other stored account settings cannot be overridden by an entry submission.

## Facebook

```twig
<input name="socialPoster[facebook][autoPost]">
<input name="socialPoster[facebook][url]">
<input name="socialPoster[facebook][message]">
<input name="socialPoster[facebook][imageField]">
```

## Twitter

```twig
<input name="socialPoster[twitter][autoPost]">
<input name="socialPoster[twitter][message]">
```

## Instagram

```twig
<input name="socialPoster[instagram][autoPost]">
<input name="socialPoster[instagram][message]">
<input name="socialPoster[instagram][imageField]">
```

## LinkedIn

```twig
<input name="socialPoster[linkedin][autoPost]">
<input name="socialPoster[linkedin][title]">
<input name="socialPoster[linkedin][url]">
<input name="socialPoster[linkedin][message]">
<input name="socialPoster[linkedin][imageField]">
```
